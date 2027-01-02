<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Eloquent\Auditing\Transaction;

use DH\Auditor\Blame\BlameContext;
use DH\Auditor\Event\Dto\AbstractAssociationEventDto;
use DH\Auditor\Event\LifecycleEvent;
use DH\Auditor\Model\TransactionInterface;
use DH\Auditor\Model\TransactionType;
use DH\Auditor\Provider\Eloquent\Auditing\Root\RootResolver;
use DH\Auditor\Provider\Eloquent\Configuration;
use DH\Auditor\Provider\Eloquent\EloquentProvider;
use DH\Auditor\Provider\Eloquent\Model\PivotTarget;
use DH\Auditor\Provider\Eloquent\Model\RootReference;
use DH\Auditor\Provider\Eloquent\Model\Transaction;
use DH\Auditor\Transaction\TransactionProcessorInterface;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Model;

/**
 * Turns the changes buffered in a Transaction into audit entries (schema v2) and dispatches a LifecycleEvent for
 * each of them.
 */
final class TransactionProcessor implements TransactionProcessorInterface
{
    use AuditTrait;

    public const int SCHEMA_VERSION = 2;

    /**
     * Keys per query when the related models of the pivot entries are read for their labels.
     */
    private const int TARGET_CHUNK_SIZE = 500;

    /**
     * Savepoint of the read of the related models of the pivot entries, on PostgreSQL (see readTargets()).
     */
    private const string TARGETS_SAVEPOINT = 'auditor_pivot_targets';

    private ?\DateTimeZone $dateTimeZone = null;

    // Per-transaction context — computed once in process(), consumed in audit()
    private ?string $createdAt = null;

    private ?string $blameId = null;

    private ?string $blameJson = null;

    private ?string $extraData = null;

    private ?Transaction $currentTransaction = null;

    private ?RootResolver $rootResolver = null;

    public function __construct(private readonly EloquentProvider $provider) {}

    /**
     * @param Transaction $transaction
     */
    public function process(TransactionInterface $transaction): void
    {
        \assert($transaction instanceof Transaction);

        $blameContext = $transaction->getBlameContext();
        $this->preComputeContext($this->blame($blameContext?->user), $blameContext);
        $this->currentTransaction = $transaction;

        try {
            $this->processInsertions($transaction);
            $this->processUpdates($transaction);
            $associated = $this->auditedPivots($transaction->getAssociated());
            $dissociated = $this->auditedPivots($transaction->getDissociated());
            $targets = $this->pivotTargets($transaction, [...$associated, ...$dissociated]);
            $this->processPivots(TransactionType::Associate, $associated, $transaction->getTransactionId(), $targets);
            $this->processPivots(TransactionType::Dissociate, $dissociated, $transaction->getTransactionId(), $targets);
            $this->processDeletions($transaction);
        } finally {
            $this->currentTransaction = null;
        }
    }

    /**
     * Writes an "insert" entry flagged with "snapshot": true for each of $models that is audited and has no audit
     * entry yet ($force snapshots them all), with $transactionId. The models of classes not audited, or without
     * audit table, are left out. With $dryRun, nothing is written.
     *
     * @param list<Model> $models
     *
     * @return int the number of models snapshotted (or that would be, in a dry run)
     */
    public function snapshot(array $models, string $transactionId, bool $force = false, bool $dryRun = false): int
    {
        $byClass = [];
        foreach ($models as $model) {
            if ($this->provider->isAudited($model) && $this->provider->hasAuditTable($model)) {
                $byClass[$model::class][] = $model;
            }
        }

        if (!$dryRun) {
            // written right away, outside of any transaction of the subscriber: the current blame context applies
            $blameContext = $this->provider->getAuditor()->getConfiguration()->getBlameContextStack()->current();
            $this->preComputeContext($this->blame($blameContext?->user), $blameContext);
        }

        $count = 0;
        foreach ($byClass as $class => $classModels) {
            $ids = [];
            foreach ($classModels as $model) {
                $id = $model->getKey();
                $ids[spl_object_id($model)] = \is_scalar($id) || $id instanceof \Stringable ? (string) $id : '';
            }

            $audited = $force ? [] : $this->auditedObjectIds($class, array_values($ids));
            foreach ($classModels as $model) {
                if (isset($audited[$ids[spl_object_id($model)]])) {
                    continue;
                }

                ++$count;
                if ($dryRun) {
                    continue;
                }

                $changeset = [];
                foreach ($model->getAttributes() as $field => $value) {
                    $changeset[(string) $field] = [null, $value];
                }

                $diff = $this->diff($model, $changeset);
                $diff['snapshot'] = true;

                $this->audit([
                    'action' => TransactionType::Insert,
                    'diff' => $diff,
                    'entity' => $class,
                    'id' => $model->getKey(),
                    'transaction_id' => $transactionId,
                    'entity_object' => $model,
                ]);
            }
        }

        return $count;
    }

    /**
     * Among $objectIds, the ones that already have an entry in the audit table of $class, as keys.
     *
     * @param list<string> $objectIds
     *
     * @return array<string, true>
     */
    private function auditedObjectIds(string $class, array $objectIds): array
    {
        if ([] === $objectIds) {
            return [];
        }

        $configuration = $this->provider->getConfiguration();
        \assert($configuration instanceof Configuration);
        $table = $configuration->getEntities()[$class]['computed_audit_table_name'] ?? null;
        \assert(\is_string($table));

        $audited = [];
        $connection = $this->provider->getStorageServiceForEntity($class)->getConnection();
        // by chunks, below the bound parameter limits of the platforms
        foreach (array_chunk(array_values(array_unique($objectIds)), 500) as $chunk) {
            $rows = $connection->table($table)->whereIn('object_id', $chunk)->distinct()->pluck('object_id');
            foreach ($rows as $objectId) {
                $audited[\is_scalar($objectId) ? (string) $objectId : ''] = true;
            }
        }

        return $audited;
    }

    /**
     * Computes the blame JSON, the extra data and the date once for the whole transaction. The impersonator of the
     * user, if any, is written in the `impersonator` key of the blame JSON, and the blame context in the `via` key.
     *
     * @param array{client_ip: ?string, impersonator: null|array{id: ?string, username: ?string, fqdn: ?string}, user_firewall: ?string, user_fqdn: ?string, user_id: ?string, username: ?string} $blame
     */
    private function preComputeContext(array $blame, ?BlameContext $blameContext): void
    {
        $tz = $this->dateTimeZone ??= new \DateTimeZone($this->provider->getAuditor()->getConfiguration()->timezone);
        $this->extraData = $this->extraData();
        $this->createdAt = new \DateTimeImmutable('now', $tz)->format('Y-m-d H:i:s.u');
        $this->blameId = $blame['user_id'];

        $hasBlame = null !== $blame['user_id']
            || null !== $blame['username']
            || null !== $blame['user_fqdn']
            || null !== $blame['user_firewall']
            || null !== $blame['client_ip']
            || null !== $blame['impersonator'];

        if (!$hasBlame && !$blameContext instanceof BlameContext) {
            $this->blameJson = null;

            return;
        }

        $blameData = [
            'username' => $blame['username'],
            'user_fqdn' => $blame['user_fqdn'],
            'user_firewall' => $blame['user_firewall'],
            'ip' => $blame['client_ip'],
        ];

        if (null !== $blame['impersonator']) {
            $blameData['impersonator'] = $blame['impersonator'];
        }

        if ($blameContext instanceof BlameContext) {
            $blameData['via'] = $blameContext->toArray();
        }

        $this->blameJson = json_encode($blameData, JSON_THROW_ON_ERROR);
    }

    private function processInsertions(Transaction $transaction): void
    {
        foreach ($transaction->getInserted() as $dto) {
            $model = $dto->source;
            \assert($model instanceof Model);

            $changeset = [];
            foreach ($dto->getChangeset() as $field => $value) {
                $changeset[(string) $field] = [null, $value];
            }

            $this->audit([
                'action' => TransactionType::Insert,
                'diff' => $this->markDirect($transaction, $model, $this->diff($model, $changeset)),
                'entity' => $model::class,
                'id' => $model->getKey(),
                'transaction_id' => $transaction->getTransactionId(),
                'entity_object' => $model,
            ]);
        }
    }

    private function processUpdates(Transaction $transaction): void
    {
        foreach ($transaction->getUpdated() as $dto) {
            $model = $dto->source;
            \assert($model instanceof Model);

            $changeset = $dto->getChangeset();
            $dirty = \is_array($changeset['dirty'] ?? null) ? $changeset['dirty'] : [];
            $originals = \is_array($changeset['originals'] ?? null) ? $changeset['originals'] : [];

            $fields = [];
            foreach ($dirty as $field => $new) {
                $fields[(string) $field] = [$originals[$field] ?? null, $new];
            }

            $diff = $this->diff($model, $fields);
            if ([] === $diff['changes']) {
                continue; // nothing audited changed
            }

            $this->audit([
                'action' => TransactionType::Update,
                'diff' => $this->markDirect($transaction, $model, $diff),
                'entity' => $model::class,
                'id' => $model->getKey(),
                'transaction_id' => $transaction->getTransactionId(),
                'entity_object' => $model,
            ]);
        }
    }

    private function processDeletions(Transaction $transaction): void
    {
        foreach ($transaction->getRemoved() as $dto) {
            $model = $dto->source;
            \assert($model instanceof Model);

            $id = $dto->getId();
            $snapshot = $transaction->getRemovalSnapshot($model);

            $this->audit([
                'action' => TransactionType::Remove,
                'diff' => $this->markDirect($transaction, $model, null === $snapshot
                    ? ['source' => $this->summarize($model, [], $id), 'changes' => []]
                    : $this->removalSnapshot($model, $snapshot, $id)),
                'entity' => $model::class,
                'id' => $id,
                'transaction_id' => $transaction->getTransactionId(),
                'entity_object' => $model,
            ] + $this->removeExtraData($transaction, $model));
        }
    }

    /**
     * Marks the diffs of an entry written for a direct statement, as those of the snapshots are.
     *
     * @param array<string, mixed> $diff
     *
     * @return array<string, mixed>
     */
    private function markDirect(Transaction $transaction, Model $model, array $diff): array
    {
        return $transaction->isDirect($model) ? $diff + ['direct' => true] : $diff;
    }

    /**
     * The extra data of a removal flagged by the subscriber (the soft_delete flag): added to the extra data of the
     * provider when it is an array, in its place otherwise.
     *
     * @return array{extra_data_override?: string}
     */
    private function removeExtraData(Transaction $transaction, Model $model): array
    {
        $flags = $transaction->getRemoveExtraData($model);
        if (null === $flags) {
            return [];
        }

        $extraData = null === $this->extraData ? [] : json_decode($this->extraData, true, 512, JSON_THROW_ON_ERROR);
        $decodedFlags = json_decode($flags, true, 512, JSON_THROW_ON_ERROR);
        if (!\is_array($extraData) || !\is_array($decodedFlags)) {
            return ['extra_data_override' => $flags];
        }

        return ['extra_data_override' => json_encode([...$extraData, ...$decodedFlags], JSON_THROW_ON_ERROR)];
    }

    /**
     * The associate or dissociate DTOs whose relation is audited: as with Doctrine, a relation ignored as a column of
     * its model (ignored_columns, #[Ignore], ignored_columns_resolver) is not.
     *
     * @param array<array-key, AbstractAssociationEventDto> $dtos
     *
     * @return list<AbstractAssociationEventDto>
     */
    private function auditedPivots(array $dtos): array
    {
        $audited = [];
        foreach ($dtos as $dto) {
            $source = $dto->source;
            \assert($source instanceof Model);

            $relation = $dto->getMapping()['relation'] ?? null;
            if (\is_string($relation)) {
                [$ignoredColumns] = $this->columnFilter($source, $this->entityConfig($source::class));
                if (isset($ignoredColumns[$relation])) {
                    continue;
                }
            }

            $audited[] = $dto;
        }

        return $audited;
    }

    /**
     * @param list<AbstractAssociationEventDto>                        $dtos
     * @param array<class-string, array<string, array<string, Model>>> $targets see pivotTargets()
     */
    private function processPivots(TransactionType $type, array $dtos, string $transactionId, array $targets): void
    {
        foreach ($dtos as $dto) {
            $source = $dto->source;
            \assert($source instanceof Model);

            $this->auditPivot($type, $source, $dto->getTarget(), $dto->getMapping(), $transactionId, $targets);
        }
    }

    /**
     * @param array<string, mixed>                                     $mapping
     * @param array<class-string, array<string, array<string, Model>>> $targets see pivotTargets()
     */
    private function auditPivot(TransactionType $type, Model $source, object $target, array $mapping, string $transactionId, array $targets): void
    {
        $relation = \is_string($mapping['relation'] ?? null) ? $mapping['relation'] : null;
        $joinTable = \is_string($mapping['join_table'] ?? null) ? $mapping['join_table'] : null;

        $targetSummary = null;
        if ($target instanceof PivotTarget) {
            $class = $this->targetClass($mapping);
            $key = $this->keyString($target->id);
            $related = null === $class || null === $key ? null : $targets[$class][$this->relatedKeyName($class, $mapping)][$key] ?? null;
            if (null !== $related) {
                try {
                    $targetSummary = $this->summarize($related, ['field' => null]);
                } catch (\Throwable) {
                    // best effort: a failing entity_label_resolver gives the Class#key label, the change is still committed
                }
            }
        }

        $diff = [
            'source' => $this->summarize($source, ['field' => $relation]),
            'target' => $targetSummary ?? $this->summarizeTarget($target, $mapping),
            'is_owning_side' => true,
        ];

        if (null !== $joinTable) {
            $diff['join_table'] = $joinTable;
        }

        $this->audit([
            'action' => $type,
            'diff' => $diff,
            'entity' => $source::class,
            'id' => $source->getKey(),
            'transaction_id' => $transactionId,
            'entity_object' => $source,
        ]);
    }

    /**
     * The related models of the pivot entries $dtos, by class, related key (the column of the related model the pivot
     * points to: its primary key unless the relation sets another one) and key value, for their labels: the models of
     * the transaction first (a model detached then deleted is gone from the table when the entries are written), then
     * the others, read with one query per class and related key, without global scopes. Classes whose label needs no
     * model (no entity_label_resolver, no __toString() of their own) are not read: their label is Class#key.
     *
     * @param list<AbstractAssociationEventDto> $dtos
     *
     * @return array<class-string, array<string, array<string, Model>>>
     */
    private function pivotTargets(Transaction $transaction, array $dtos): array
    {
        $configuration = $this->provider->getConfiguration();
        \assert($configuration instanceof Configuration);
        $hasResolver = null !== $configuration->getEntityLabelResolver();

        $labelled = [];
        $wanted = [];
        foreach ($dtos as $dto) {
            $target = $dto->getTarget();
            $mapping = $dto->getMapping();
            $class = $this->targetClass($mapping);
            $key = $target instanceof PivotTarget ? $this->keyString($target->id) : null;
            if (null === $class || null === $key) {
                continue;
            }

            if ($labelled[$class] ??= $hasResolver || $this->hasOwnToString(new $class())) {
                $wanted[$class][$this->relatedKeyName($class, $mapping)][$key] = $target->id;
            }
        }

        if ([] === $wanted) {
            return [];
        }

        $targets = [];
        foreach ([$transaction->getInserted(), $transaction->getUpdated(), $transaction->getRemoved(), $transaction->getAssociated(), $transaction->getDissociated()] as $transactionDtos) {
            foreach ($transactionDtos as $dto) {
                $model = $dto->source;
                if (!$model instanceof Model || !isset($wanted[$model::class])) {
                    continue;
                }

                foreach (array_keys($wanted[$model::class]) as $keyName) {
                    $key = $this->keyString($model->getAttribute($keyName));
                    if (null !== $key && isset($wanted[$model::class][$keyName][$key])) {
                        $targets[$model::class][$keyName][$key] = $model;
                        unset($wanted[$model::class][$keyName][$key]);
                    }
                }
            }
        }

        foreach ($wanted as $class => $byKeyName) {
            foreach ($byKeyName as $keyName => $ids) {
                foreach (array_chunk(array_values($ids), self::TARGET_CHUNK_SIZE) as $chunk) {
                    foreach ($this->readTargets($class, $keyName, $chunk) as $model) {
                        $key = $this->keyString($model->getAttribute($keyName));
                        if (null !== $key) {
                            $targets[$class][$keyName][$key] = $model;
                        }
                    }
                }
            }
        }

        return $targets;
    }

    /**
     * The models of $class whose $keyName is in $keys, without global scopes; none when the read fails (best effort: the
     * targets are then labelled Class#key and the change is still committed). Inside a transaction on PostgreSQL, where
     * a failed statement aborts the transaction, the read is made in a savepoint.
     *
     * @param class-string<Model> $class
     * @param list<mixed>         $keys
     *
     * @return list<Model>
     */
    private function readTargets(string $class, string $keyName, array $keys): array
    {
        $query = $class::query()->withoutGlobalScopes()->whereIn($keyName, $keys);
        $connection = $query->getConnection();
        \assert($connection instanceof Connection);
        $savepoint = $connection->transactionLevel() > 0 && 'pgsql' === $connection->getDriverName() ? self::TARGETS_SAVEPOINT : null;

        try {
            if (null !== $savepoint) {
                $connection->getPdo()->exec('SAVEPOINT '.$savepoint);
            }

            $models = [];
            foreach ($query->get() as $model) {
                \assert($model instanceof Model);
                $models[] = $model;
            }

            if (null !== $savepoint) {
                $connection->getPdo()->exec('RELEASE SAVEPOINT '.$savepoint);
            }

            return $models;
        } catch (\Throwable) {
            if (null !== $savepoint) {
                try {
                    $connection->getPdo()->exec('ROLLBACK TO SAVEPOINT '.$savepoint);
                } catch (\Throwable) {
                    // the connection is gone: the commit fails anyway
                }
            }

            return [];
        }
    }

    /**
     * @param array<string, mixed> $mapping
     *
     * @return null|class-string<Model>
     */
    private function targetClass(array $mapping): ?string
    {
        $class = $mapping['target_class'] ?? null;

        return \is_string($class) && is_subclass_of($class, Model::class) ? $class : null;
    }

    /**
     * The column of the related model a pivot entry points to: the related key of its relation, or the primary key
     * when the relation is not known.
     *
     * @param class-string<Model>  $class
     * @param array<string, mixed> $mapping
     */
    private function relatedKeyName(string $class, array $mapping): string
    {
        $relatedKey = $mapping['related_key'] ?? null;

        return \is_string($relatedKey) ? $relatedKey : new $class()->getKeyName();
    }

    private function keyString(mixed $key): ?string
    {
        return \is_scalar($key) || $key instanceof \Stringable ? (string) $key : null;
    }

    /**
     * Summary of the target of a pivot change: the related model when it was read (see pivotTargets()), otherwise
     * Class#key as label, the key written under the name of the related key.
     *
     * @param array<string, mixed> $mapping
     *
     * @return array<string, mixed>
     */
    private function summarizeTarget(object $target, array $mapping): array
    {
        if ($target instanceof Model) {
            return $this->summarize($target, ['field' => null]);
        }

        $id = $target instanceof PivotTarget ? $target->id : null;
        $class = $this->targetClass($mapping);
        $keyName = 'id';
        $table = null;

        if (null !== $class) {
            $keyName = $this->relatedKeyName($class, $mapping);
            $table = new $class()->getTable();
        }

        $summary = [
            $keyName => $id,
            'class' => $class ?? (\is_string($mapping['target_class'] ?? null) ? $mapping['target_class'] : null),
            'label' => ($class ?? 'unknown').(null === $id ? '' : '#'.($this->keyString($id) ?? '')),
            'table' => $table,
            'field' => null,
        ];

        if ('id' !== $keyName) {
            $summary['pkName'] = $keyName;
        }

        return $summary;
    }

    private function notify(array $payload, ?object $entity = null): void
    {
        $dispatcher = $this->provider->getAuditor()->getEventDispatcher();
        $dispatcher->dispatch(new LifecycleEvent($payload, $entity));
    }

    /**
     * @param array{action: TransactionType, diff: array<string, mixed>, entity: string, id: mixed, transaction_id: string, entity_object: Model, extra_data_override?: ?string} $data
     */
    private function audit(array $data): void
    {
        $entity = $data['entity'];
        $configuration = $this->provider->getConfiguration();
        \assert($configuration instanceof Configuration);
        $entities = $configuration->getEntities();

        if (!isset($entities[$entity]['computed_audit_table_name'])) {
            return;
        }

        $id = $data['id'];

        $payload = [
            'entity' => $entity,
            'table' => $entities[$entity]['computed_audit_table_name'],
            'schema_version' => self::SCHEMA_VERSION,
            'type' => $data['action']->value,
            'object_id' => \is_scalar($id) || $id instanceof \Stringable ? (string) $id : '',
            'discriminator' => null,
            'transaction_id' => $data['transaction_id'],
            'diffs' => json_encode($data['diff'], JSON_THROW_ON_ERROR),
            // a per-entry extra_data override wins over the global extra data provider
            'extra_data' => \array_key_exists('extra_data_override', $data) ? $data['extra_data_override'] : $this->extraData,
            'blame_id' => $this->blameId,
            'blame' => $this->blameJson,
            'created_at' => $this->createdAt,
        ];

        $roots = $this->roots($data['entity_object']);
        if ([] !== $roots) {
            $payload['roots'] = $roots;
        }

        $this->notify($payload, $data['entity_object']);
    }

    /**
     * Audit roots of an entry: the ones collected when the change was recorded or, failing that, the ones found now.
     *
     * @return list<array{root_class: string, root_id: string, root_path: string}>
     */
    private function roots(Model $model): array
    {
        $configuration = $this->provider->getConfiguration();
        \assert($configuration instanceof Configuration);
        if (!$configuration->hasRoots($model::class)) {
            return [];
        }

        if ($this->currentTransaction instanceof Transaction && $this->currentTransaction->hasRoots($model)) {
            $references = $this->currentTransaction->getRoots($model);
        } else {
            $this->rootResolver ??= new RootResolver($this->provider);
            $references = $this->rootResolver->resolve($model);
        }

        return array_values(array_filter(\array_map(static fn (RootReference $reference): ?array => $reference->toArray(), $references)));
    }
}
