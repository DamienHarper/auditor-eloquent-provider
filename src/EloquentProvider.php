<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Eloquent;

use DH\Auditor\Event\LifecycleEvent;
use DH\Auditor\EventSubscriber\AuditEventSubscriber;
use DH\Auditor\Exception\ProviderException;
use DH\Auditor\Provider\AbstractProvider;
use DH\Auditor\Provider\ConfigurationInterface;
use DH\Auditor\Provider\Eloquent\Auditing\Attribute\AttributeLoader;
use DH\Auditor\Provider\Eloquent\Auditing\DirectQuery\DirectQueryAuditor;
use DH\Auditor\Provider\Eloquent\Auditing\Event\EloquentSubscriber;
use DH\Auditor\Provider\Eloquent\Auditing\Integrity\ChainHeads;
use DH\Auditor\Provider\Eloquent\Auditing\Integrity\KnownHeads;
use DH\Auditor\Provider\Eloquent\Auditing\NotAuditedReason;
use DH\Auditor\Provider\Eloquent\Auditing\Transaction\TransactionManager;
use DH\Auditor\Provider\Eloquent\Model\Transaction;
use DH\Auditor\Provider\Eloquent\Persistence\AuditInsertBuffer;
use DH\Auditor\Provider\Eloquent\Service\AuditingService;
use DH\Auditor\Provider\Eloquent\Service\StorageService;
use DH\Auditor\Provider\Eloquent\Tests\EloquentProviderTest;
use DH\Auditor\Provider\ProviderInterface;
use DH\Auditor\Provider\Service\AuditingServiceInterface;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Model;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerAwareInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Contracts\Service\ResetInterface;

/**
 * @see EloquentProviderTest
 */
final class EloquentProvider extends AbstractProvider implements LoggerAwareInterface, ResetInterface
{
    /**
     * Columns of the audit tables (schema v2) written by persist(), in the order of the values.
     */
    public const array COLUMNS = [
        'schema_version',
        'type',
        'object_id',
        'discriminator',
        'transaction_id',
        'diffs',
        'extra_data',
        'blame_id',
        'blame',
        'created_at',
    ];

    /**
     * Columns of a chained audit table written by persist(), in the order of the values.
     */
    public const array CHAINED_COLUMNS = [...self::COLUMNS, 'hash', 'previous_hash'];

    /**
     * Columns of the audit root index table, in the order of the values.
     */
    public const array ROOT_COLUMNS = [
        'root_class',
        'root_id',
        'root_path',
        'audit_table',
        'object_id',
        'transaction_id',
        'created_at',
    ];

    private readonly TransactionManager $transactionManager;

    /** @var array<string, array{\PDO, list<string>, \PDOStatement}> Single-row INSERT statements keyed by "spl_object_id(pdo).table" */
    private array $preparedStatements = [];

    /**
     * Buffer of the database transaction being committed, if any: with a positive `batch_size`, audit entries are
     * written with multi-row INSERT statements right before the COMMIT.
     */
    private ?AuditInsertBuffer $activeBuffer = null;

    /** @var EloquentSubscriber[] */
    private array $subscribers = [];

    /** @var array<string, true> root index rows written for the current transaction id, to write each one once */
    private array $writtenRootRows = [];

    private ?string $writtenRootRowsTransaction = null;

    private ?ContainerInterface $diffLabelResolverLocator = null;

    /**
     * Chain heads of the database transaction being committed, null outside of a commit or without integrity.
     */
    private ?ChainHeads $chainHeads = null;

    private readonly KnownHeads $knownHeads;

    private LoggerInterface $logger;

    private ?DirectQueryAuditor $directQueryAuditor = null;

    public function __construct(ConfigurationInterface $configuration)
    {
        $this->configuration = $configuration;
        $this->transactionManager = new TransactionManager($this);
        $this->knownHeads = new KnownHeads();
        $this->logger = new NullLogger();

        \assert($this->configuration instanceof Configuration);
        $this->configuration->setProvider($this);
    }

    public function getTransactionManager(): TransactionManager
    {
        return $this->transactionManager;
    }

    /**
     * Sets the logger of the warnings of the provider (`direct_queries` option); they are dropped without it.
     */
    public function setLogger(LoggerInterface $logger): void
    {
        $this->logger = $logger;
    }

    public function getLogger(): LoggerInterface
    {
        return $this->logger;
    }

    /**
     * Sets the PSR-11 container in which the #[DiffLabel] resolvers are found, by the FQCN given to the attribute.
     * Without it, or when it does not have a resolver, the values are recorded without label.
     */
    public function setDiffLabelResolverLocator(ContainerInterface $locator): void
    {
        $this->diffLabelResolverLocator = $locator;
    }

    public function getDiffLabelResolverLocator(): ?ContainerInterface
    {
        return $this->diffLabelResolverLocator;
    }

    /**
     * Resets the provider state for long-running processes (e.g. Laravel Queue workers).
     *
     * Clears cached prepared statements that may reference stale database connections
     * after a connection reset, and resets all subscriber transaction caches.
     */
    public function reset(): void
    {
        $this->preparedStatements = [];
        $this->activeBuffer = null;
        $this->writtenRootRows = [];
        $this->writtenRootRowsTransaction = null;
        $this->chainHeads = null;
        $this->knownHeads->clear();

        foreach ($this->subscribers as $subscriber) {
            $subscriber->reset();
        }

        $this->directQueryAuditor?->reset();
    }

    /**
     * The changes of the database transaction in progress on a connection, not written to the audit tables yet.
     */
    public function getCurrentTransaction(Connection $connection): ?Transaction
    {
        foreach ($this->subscribers as $subscriber) {
            $transaction = $subscriber->getTransaction((string) $connection->getName());
            if ($transaction instanceof Transaction) {
                return $transaction;
            }
        }

        return null;
    }

    #[\Override]
    public function registerAuditingService(AuditingServiceInterface $service): ProviderInterface
    {
        parent::registerAuditingService($service);

        \assert($service instanceof AuditingService);
        $dispatcher = Model::getEventDispatcher();

        if (null === $dispatcher) {
            throw new ProviderException('No Eloquent event dispatcher found. Make sure Eloquent is booted (e.g. via Capsule::bootEloquent()).');
        }

        // one subscriber hears the models of every connection: a second one would audit each change twice
        if ($this->isListeningTo($dispatcher)) {
            $this->directQueryAuditor?->watch($service->getConnection());

            return $this;
        }

        $subscriber = new EloquentSubscriber($this);
        $subscriber->register($dispatcher);

        $this->subscribers[] = $subscriber;

        \assert($this->configuration instanceof Configuration);   // helps PHPStan
        if ($this->configuration->watchesDirectQueries()) {
            // UPDATE and DELETE statements run without the model events the subscriber hears
            $this->directQueryAuditor ??= new DirectQueryAuditor($this);
            $this->directQueryAuditor->register($dispatcher, [$service->getConnection()]);
        }

        return $this;
    }

    /**
     * The subscriber that buffers the changes made on a connection: the one that hears its transactions, otherwise the
     * last one registered.
     *
     * @internal
     */
    public function getSubscriberOf(Connection $connection): EloquentSubscriber
    {
        $subscriber = array_find($this->subscribers, static fn (EloquentSubscriber $subscriber): bool => $subscriber->isListeningTo($connection->getEventDispatcher()))
            ?? array_last($this->subscribers);
        \assert($subscriber instanceof EloquentSubscriber);   // created with the direct query auditor

        return $subscriber;
    }

    /**
     * Returns the storage service responsible for the given entity.
     */
    public function getStorageServiceForEntity(string $entity): StorageService
    {
        $this->checkStorageMapper();

        \assert($this->configuration instanceof Configuration);
        $storageMapper = $this->configuration->getStorageMapper();

        if (null === $storageMapper || 1 === \count($this->getStorageServices())) {
            /** @var array<StorageService> $services */
            $services = $this->getStorageServices();

            return array_values($services)[0];
        }

        if (\is_string($storageMapper) && class_exists($storageMapper)) {
            $storageMapper = new $storageMapper();
        }

        \assert(\is_callable($storageMapper));

        return $storageMapper($entity, $this->getStorageServices());
    }

    /**
     * Sets the buffer of the database transaction being committed (null when no commit is in progress) and returns
     * the previous one, to restore once that commit is processed: a commit may happen while another one is processed.
     *
     * @internal
     */
    public function useInsertBuffer(?AuditInsertBuffer $buffer): ?AuditInsertBuffer
    {
        $previous = $this->activeBuffer;
        $this->activeBuffer = $buffer;

        return $previous;
    }

    /**
     * Sets the chain heads of the database transaction being committed and returns the previous ones, to restore once
     * that commit is processed.
     *
     * @internal
     */
    public function useChainHeads(?ChainHeads $chainHeads): ?ChainHeads
    {
        $previous = $this->chainHeads;
        $this->chainHeads = $chainHeads;

        return $previous;
    }

    /**
     * New chain heads for the database transaction of $connection, null when no audit table is chained.
     *
     * @internal
     */
    public function createChainHeads(?Connection $connection = null): ?ChainHeads
    {
        \assert($this->configuration instanceof Configuration);   // helps PHPStan

        return $this->configuration->hasIntegrity() ? $this->newChainHeads(connection: $connection) : null;
    }

    /**
     * New chain heads, e.g. to write a checkpoint. Without $remember, the heads found are not remembered for the next
     * transactions (by a transaction that does not commit once its entries are written). With $connection, the heads
     * of another connection are refused.
     *
     * @internal
     */
    public function newChainHeads(bool $remember = true, ?Connection $connection = null): ChainHeads
    {
        \assert($this->configuration instanceof Configuration);   // helps PHPStan

        return new ChainHeads($this->configuration->getChainTableName(), $remember ? $this->knownHeads : null, $connection);
    }

    /**
     * Locks at once the heads of the chained audit tables the changes of $transaction are written to on the storage
     * connection of its connection, so that concurrent transactions lock them in the same order. A table missed here
     * is locked at its first entry.
     *
     * @internal
     */
    public function lockChainHeads(ChainHeads $chainHeads, Connection $connection, Transaction $transaction): void
    {
        $classes = [];
        foreach ([$transaction->getInserted(), $transaction->getUpdated(), $transaction->getRemoved(), $transaction->getAssociated(), $transaction->getDissociated()] as $dtos) {
            foreach ($dtos as $dto) {
                $classes[$dto->source::class] = true;
            }
        }

        $auditTables = [];
        foreach (array_keys($classes) as $class) {
            $auditTable = $this->chainedAuditTable($class, $connection);
            if (null !== $auditTable) {
                $auditTables[] = $auditTable;
            }
        }

        $chainHeads->lock($connection, $auditTables);
    }

    /**
     * The audit table of a model when it is chained and stored on $connection, null otherwise.
     *
     * @internal
     */
    public function chainedAuditTable(string $class, Connection $connection): ?string
    {
        \assert($this->configuration instanceof Configuration);   // helps PHPStan
        $entities = $this->configuration->getEntities();
        $auditTable = \is_array($entities[$class] ?? null) ? ($entities[$class]['computed_audit_table_name'] ?? null) : null;

        return \is_string($auditTable) && $this->configuration->isChainedAuditTable($auditTable)
            && $this->getStorageServiceForEntity($class)->getConnection()->getPdo() === $connection->getPdo() ? $auditTable : null;
    }

    /**
     * Batch size of the audit entries of a transaction: the `batch_size` option, or with "auto", AUTO_BATCH_SIZE unless
     * something could read the id of a persisted entry, which a buffered entry does not have.
     *
     * @internal
     */
    public function batchSize(): int
    {
        \assert($this->configuration instanceof Configuration);   // helps PHPStan
        if (!$this->configuration->isBatchSizeAuto()) {
            return $this->configuration->getBatchSize();
        }

        return $this->canReadEntryIds() ? 0 : $this->configuration->getBatchSize();
    }

    public function persist(LifecycleEvent $event): void
    {
        $payload = $event->getPayload();
        $auditTable = $payload['table'];
        $entity = $payload['entity'];
        $roots = \is_array($payload['roots'] ?? null) ? $payload['roots'] : [];
        unset($payload['table'], $payload['entity'], $payload['roots']);

        \assert($this->configuration instanceof Configuration);
        $isChained = $this->configuration->isChainedAuditTable($auditTable);
        if ($isChained && $this->isPersistedApart($entity, $payload['transaction_id'] ?? null)) {
            // written outside of a commit (e.g. by a listener, also while another connection commits): its chain head
            // is locked and saved around it
            $this->persistLinked($event, $entity);

            return;
        }

        $columns = $isChained ? self::CHAINED_COLUMNS : self::COLUMNS;
        $buffer = $this->activeBuffer;
        if ($buffer instanceof AuditInsertBuffer) {
            // written when the database transaction is committed: the id of the audit entry is not known yet
            try {
                $storageService = $this->getStorageServiceForEntity($entity);
                if ($isChained) {
                    \assert($this->chainHeads instanceof ChainHeads);
                    [$payload['hash'], $payload['previous_hash']] = $this->chainHeads->link($storageService->getConnection(), $auditTable, $payload);
                }

                $values = $this->values($payload, $columns);
                $pdo = $storageService->getConnection()->getPdo();
                $buffer->add($pdo, $auditTable, $values, $columns);
                foreach ($this->rootRows($roots, $auditTable, $payload) as $rootRow) {
                    $buffer->add($pdo, $this->configuration->getRootIndexTableName(), $rootRow, self::ROOT_COLUMNS);
                }
            } catch (\Throwable $throwable) {
                // the auditor ignores this exception when another storage provider persisted the entry: the buffer
                // reports it when the transaction is committed
                $buffer->fail($throwable);
            }

            return;
        }

        $storageService = $this->getStorageServiceForEntity($entity);
        if ($isChained) {
            // the head moves once the entry is written: an INSERT that fails (its exception may be ignored when
            // another storage provider stored the entry) leaves the chain as it was
            \assert($this->chainHeads instanceof ChainHeads);
            [$payload['hash'], $payload['previous_hash']] = $this->chainHeads->next($storageService->getConnection(), $auditTable, $payload);
        }

        $pdo = $storageService->getConnection()->getPdo();

        $statement = $this->prepareRowInsert($pdo, $auditTable, $columns);
        $statement->execute($this->values($payload, $columns));
        if ($isChained) {
            \assert($this->chainHeads instanceof ChainHeads && \is_string($payload['hash']));
            $this->chainHeads->move($storageService->getConnection(), $auditTable, $payload['hash']);
        }

        $id = $pdo->lastInsertId();

        $rootRows = $this->rootRows($roots, $auditTable, $payload);
        if ([] !== $rootRows) {
            $rootStatement = $this->prepareRowInsert($pdo, $this->configuration->getRootIndexTableName(), self::ROOT_COLUMNS);
            foreach ($rootRows as $rootRow) {
                $rootStatement->execute($rootRow);
            }
        }

        $payload = $event->getPayload();
        $payload['id'] = is_numeric($id) ? (int) $id : 0;
        $event->setPayload($payload);
    }

    public function isAuditable(object|string $entity): bool
    {
        $class = \is_object($entity) ? $entity::class : $entity;
        \assert($this->configuration instanceof Configuration);

        return \array_key_exists($class, $this->configuration->getEntities());
    }

    /**
     * Returns true if $entity is auditable and has an audit table.
     *
     * An auditable entity has no audit table when the "skip_disabled_entities" option is on and the entity is
     * disabled by its configuration (e.g. #[Auditable(enabled: false)]).
     */
    public function hasAuditTable(object|string $entity): bool
    {
        if (!$this->isAuditable($entity)) {
            return false;
        }

        \assert($this->configuration instanceof Configuration);

        return !$this->configuration->isAuditTableSkipped(\is_object($entity) ? $entity::class : $entity);
    }

    public function isAudited(object|string $entity): bool
    {
        return !$this->getEntityNotAuditedReason($entity) instanceof NotAuditedReason;
    }

    /**
     * Returns true if $field is audited.
     *
     * A field is audited when its entity is audited, the field is not ignored (globally, for its entity, or by
     * #[Ignore]) and, when "audited_columns" is set for its entity, is listed there. When $entity is a model, the
     * "ignored_columns_resolver" is applied too.
     */
    public function isAuditedField(object|string $entity, string $field): bool
    {
        return !$this->getFieldNotAuditedReason($entity, $field) instanceof NotAuditedReason;
    }

    /**
     * Why the changes of $entity, or of its $field when given, are not audited; null when they are. It is what
     * isAudited() and isAuditedField() answer from.
     */
    public function getNotAuditedReason(object|string $entity, ?string $field = null): ?NotAuditedReason
    {
        return null === $field ? $this->getEntityNotAuditedReason($entity) : $this->getFieldNotAuditedReason($entity, $field);
    }

    /**
     * Whether the provider hears the events of $dispatcher.
     *
     * @internal
     */
    public function isListeningTo(?Dispatcher $dispatcher): bool
    {
        return array_any($this->subscribers, static fn (EloquentSubscriber $subscriber): bool => $subscriber->isListeningTo($dispatcher));
    }

    public function supportsStorage(): bool
    {
        return true;
    }

    public function supportsAuditing(): bool
    {
        return true;
    }

    public function setStorageMapper(callable $storageMapper): void
    {
        \assert($this->configuration instanceof Configuration);
        $this->configuration->setStorageMapper($storageMapper);
    }

    /**
     * Loads PHP attribute configuration for the specified model classes.
     *
     * @param array<string>        $modelClasses
     * @param array<string, mixed> $existing
     */
    public function loadAttributes(array $modelClasses, array $existing = []): self
    {
        \assert($this->configuration instanceof Configuration);
        $loader = new AttributeLoader();
        $merged = $loader->load($modelClasses, $existing);
        $this->configuration->setEntities($merged);

        return $this;
    }

    public function isStorageMapperRequired(): bool
    {
        return \count($this->getStorageServices()) > 1;
    }

    /**
     * Single-row INSERT statement of a table, prepared once per connection and table (until reset()).
     *
     * @param list<string> $columns
     *
     * @internal
     */
    public function prepareRowInsert(\PDO $pdo, string $table, array $columns): \PDOStatement
    {
        $key = spl_object_id($pdo).'.'.$table;  // a cached statement keeps its PDO: the id is not reused meanwhile
        $cached = $this->preparedStatements[$key] ?? null;
        if (null !== $cached && $cached[1] === $columns) {
            return $cached[2];
        }

        $this->forgetStatementsOfClosedConnections();
        $statement = $pdo->prepare(\sprintf(
            'INSERT INTO %s (%s) VALUES (%s)',
            $table,
            implode(', ', $columns),
            implode(', ', array_fill(0, \count($columns), '?'))
        ));
        $this->preparedStatements[$key] = [$pdo, $columns, $statement];

        return $statement;
    }

    /**
     * The values of the columns of an entry, in their order.
     *
     * @param array<string, mixed> $payload
     * @param list<string>         $columns
     *
     * @return list<mixed>
     */
    private function values(array $payload, array $columns): array
    {
        $values = [];
        foreach ($columns as $column) {
            $values[] = $payload[$column] ?? null;
        }

        return $values;
    }

    /**
     * Whether an entry of a chained audit table is persisted apart from the commit in progress: there is none, or it
     * commits another connection and the entry is not one of its transactions (an entry dispatched by hand). An entry
     * of that transaction stored on another connection is refused when its head is locked.
     */
    private function isPersistedApart(string $entity, mixed $transactionId): bool
    {
        if (!$this->chainHeads instanceof ChainHeads) {
            return true;
        }

        return !$this->chainHeads->accepts($this->getStorageServiceForEntity($entity)->getConnection())
            && !$this->chainHeads->hasTransaction($transactionId);
    }

    /**
     * Persists an entry of a chained audit table outside of a commit: its chain head is locked and saved around it,
     * in a database transaction of its own when none is active.
     */
    private function persistLinked(LifecycleEvent $event, string $entity): void
    {
        $storageService = $this->getStorageServiceForEntity($entity);
        $connection = $storageService->getConnection();
        $inTransaction = $connection->getPdo()->inTransaction();
        $persist = function () use ($event, $inTransaction): void {
            // inside a transaction that goes on, the heads found are not remembered: it may have created them, and
            // be rolled back
            $chainHeads = $this->newChainHeads(remember: !$inTransaction);
            $previous = $this->useChainHeads($chainHeads);
            // written now, with its head: never in the buffer of a commit of another connection, written later
            $previousBuffer = $this->useInsertBuffer(null);

            try {
                $this->persist($event);
                $chainHeads->save();
            } finally {
                $this->useInsertBuffer($previousBuffer);
                $this->useChainHeads($previous);
            }
        };

        if ($inTransaction) {
            $persist();
        } else {
            $connection->transaction($persist);
        }
    }

    /**
     * Drops the statements of a PDO that no storage connection uses any more (Laravel gives a connection a new PDO when
     * it reconnects): a statement keeps its PDO, and so the database connection, open.
     */
    private function forgetStatementsOfClosedConnections(): void
    {
        $current = [];
        foreach ($this->getStorageServices() as $service) {
            \assert($service instanceof StorageService);
            $pdo = $service->getConnection()->getRawPdo();
            if ($pdo instanceof \PDO) {
                $current[spl_object_id($pdo)] = true;
            }
        }

        $this->preparedStatements = array_filter(
            $this->preparedStatements,
            static fn (array $cached): bool => isset($current[spl_object_id($cached[0])]),
        );
    }

    /**
     * Rows of the audit root index for an entry, in the order of ROOT_COLUMNS. A root is indexed once per entity and
     * transaction, however many entries the entity has in the transaction.
     *
     * @param array<mixed>         $roots
     * @param array<string, mixed> $payload
     *
     * @return list<list<mixed>>
     */
    private function rootRows(array $roots, string $auditTable, array $payload): array
    {
        $transactionId = \is_string($payload['transaction_id'] ?? null) ? $payload['transaction_id'] : null;
        if ($transactionId !== $this->writtenRootRowsTransaction) {
            $this->writtenRootRows = [];
            $this->writtenRootRowsTransaction = $transactionId;
        }

        $rows = [];
        foreach ($roots as $root) {
            if (!\is_array($root)) {
                continue;
            }

            $key = implode("\0", [$root['root_class'] ?? '', $root['root_id'] ?? '', $root['root_path'] ?? '', $auditTable, $payload['object_id'] ?? '']);
            if (isset($this->writtenRootRows[$key])) {
                continue;
            }

            $this->writtenRootRows[$key] = true;
            $rows[] = [
                $root['root_class'] ?? null,
                $root['root_id'] ?? null,
                $root['root_path'] ?? null,
                $auditTable,
                $payload['object_id'] ?? null,
                $transactionId,
                $payload['created_at'] ?? null,
            ];
        }

        return $rows;
    }

    private function checkStorageMapper(): self
    {
        \assert($this->configuration instanceof Configuration);
        if (null === $this->configuration->getStorageMapper() && $this->isStorageMapperRequired()) {
            throw new ProviderException('You must provide a mapper callback to map audits to storage.');
        }

        return $this;
    }

    /**
     * Whether a LifecycleEvent listener runs after the auditor's subscriber, which persists the entries, and so gets the
     * payload once this provider has added the id to it, or another storage provider persists them. Listeners are
     * compared by their position in the sorted list, so that one of the same priority added later counts too.
     */
    private function canReadEntryIds(): bool
    {
        $auditor = $this->getAuditor();
        $subscriberSeen = false;
        foreach ($auditor->getEventDispatcher()->getListeners(LifecycleEvent::class) as $listener) {
            if ($subscriberSeen) {
                return true;
            }

            $subscriberSeen = $listener instanceof AuditEventSubscriber || (\is_array($listener) && ($listener[0] ?? null) instanceof AuditEventSubscriber);
        }

        if (!$subscriberSeen) {
            // the subscriber is not listed as such (a listener wrapped by a decorator): nothing tells when the other
            // listeners run
            return true;
        }

        // another storage provider: one registered after this one gets the payload with the id, and the auditor ignores
        // the failure of this one while another stores the entry, which a buffer written at the commit cannot follow
        return array_any($auditor->getProviders(), fn (ProviderInterface $provider): bool => $provider !== $this && $provider->supportsStorage() && $auditor->isStorageEnabled($provider));
    }

    private function getEntityNotAuditedReason(object|string $entity): ?NotAuditedReason
    {
        if (!$this->auditor?->getConfiguration()->enabled) {
            return NotAuditedReason::AuditorDisabled;
        }

        // auditing switched off for this provider with Auditor::disableAuditing()
        if ($this->auditor->hasProvider(self::class) && !$this->auditor->isAuditingEnabled($this)) {
            return NotAuditedReason::ProviderDisabled;
        }

        \assert($this->configuration instanceof Configuration);
        $class = \is_object($entity) ? $entity::class : $entity;
        $entities = $this->configuration->getEntities();
        if (!\array_key_exists($class, $entities)) {
            return NotAuditedReason::EntityNotAuditable;
        }

        return (bool) ($entities[$class]['enabled'] ?? true) ? null : NotAuditedReason::EntityDisabled;
    }

    private function getFieldNotAuditedReason(object|string $entity, string $field): ?NotAuditedReason
    {
        \assert($this->configuration instanceof Configuration);
        if (\in_array($field, $this->configuration->getIgnoredColumns(), true)) {
            return NotAuditedReason::FieldIgnoredGlobally;
        }

        $reason = $this->getEntityNotAuditedReason($entity);
        if ($reason instanceof NotAuditedReason) {
            return $reason;
        }

        $entityOptions = $this->configuration->getEntities()[\is_object($entity) ? $entity::class : $entity];
        if (isset($entityOptions['ignored_columns']) && \in_array($field, $entityOptions['ignored_columns'], true)) {
            return NotAuditedReason::FieldIgnored;
        }

        // is there an allowlist and is the field missing from it?
        if (\is_array($entityOptions['audited_columns'] ?? null) && !\in_array($field, $entityOptions['audited_columns'], true)) {
            return NotAuditedReason::FieldNotListed;
        }

        // does the resolver ignore the field for this model?
        return $entity instanceof Model && \in_array($field, $this->configuration->resolveIgnoredColumns($entity), true)
            ? NotAuditedReason::FieldIgnoredByResolver
            : null;
    }
}
