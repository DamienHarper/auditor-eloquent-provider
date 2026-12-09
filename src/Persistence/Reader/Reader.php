<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Eloquent\Persistence\Reader;

use DH\Auditor\Attribute\Security;
use DH\Auditor\Exception\AccessDeniedException;
use DH\Auditor\Exception\InvalidArgumentException;
use DH\Auditor\History\BlameOrigin;
use DH\Auditor\History\Change;
use DH\Auditor\History\ChangeExtractor;
use DH\Auditor\History\ChangeKind;
use DH\Auditor\Model\Entry;
use DH\Auditor\Model\TransactionType;
use DH\Auditor\Provider\Eloquent\Configuration;
use DH\Auditor\Provider\Eloquent\EloquentProvider;
use DH\Auditor\Provider\Eloquent\Persistence\Helper\JsonPlatformHelper;
use DH\Auditor\Provider\Eloquent\Persistence\Reader\Filter\BlameOriginFilter;
use DH\Auditor\Provider\Eloquent\Persistence\Reader\Filter\ChangedFieldFilter;
use DH\Auditor\Provider\Eloquent\Persistence\Reader\Filter\NullFilter;
use DH\Auditor\Provider\Eloquent\Persistence\Reader\Filter\RootFilter;
use DH\Auditor\Provider\Eloquent\Persistence\Reader\Filter\SimpleFilter;
use Symfony\Component\OptionsResolver\Options;
use Symfony\Component\OptionsResolver\OptionsResolver;

final class Reader
{
    public const int PAGE_SIZE = 50;

    /**
     * Whether the audit tables still have the legacy transaction_hash column, by connection and table.
     *
     * @var array<string, bool>
     */
    private array $legacyTransactionHash = [];

    public function __construct(private readonly EloquentProvider $provider) {}

    public function getProvider(): EloquentProvider
    {
        return $this->provider;
    }

    /**
     * Creates a pre-configured Query for the given entity. The read scope (see Configuration::setReadScope()) is
     * applied to it.
     *
     * @param array<string, mixed> $options
     */
    public function createQuery(string $entity, array $options = []): Query
    {
        $this->checkAuditable($entity);
        $this->checkRoles($entity, Security::VIEW_SCOPE);

        $resolver = new OptionsResolver();
        $this->configureOptions($resolver);
        $config = $resolver->resolve($options);

        $storageService = $this->provider->getStorageServiceForEntity($entity);
        $connection = $storageService->getConnection();
        $timezone = $this->provider->getAuditor()->getConfiguration()->timezone;

        $configuration = $this->provider->getConfiguration();
        \assert($configuration instanceof Configuration);

        $query = new Query($this->getEntityAuditTableName($entity), $connection, $timezone);
        $query
            ->setEntity($entity)
            ->setRootIndexTable($configuration->getRootIndexTableName())
            ->addOrderBy(Query::CREATED_AT, 'DESC')
            ->addOrderBy(Query::ID, 'DESC')
        ;

        if (null !== $config['type']) {
            $query->addFilter(new SimpleFilter(Query::TYPE, $config['type']));
        }

        if (null !== $config['object_id']) {
            $query->addFilter(new SimpleFilter(Query::OBJECT_ID, $config['object_id']));
        }

        if (null !== $config['blame_id'] || null !== $config['user_id']) {
            $blameId = $config['blame_id'] ?? $config['user_id'];
            $query->addFilter(new SimpleFilter(Query::USER_ID, $blameId));
        }

        $transactionId = $config['transaction_id'] ?? $config['transaction_hash'];
        if (null !== $transactionId) {
            $query->addFilter(new SimpleFilter(Query::TRANSACTION_ID, $transactionId));
        }

        if (null !== $config['changed_field'] && [] !== $config['changed_field']) {
            $query->addFilter(new ChangedFieldFilter($config['changed_field']));
        }

        if (null !== $config['blame_origin'] && [] !== $config['blame_origin']) {
            $query->addFilter(new BlameOriginFilter($config['blame_origin']));
        }

        if (\is_array($config['root'])) {
            /** @var array{0: string, 1: int|string, 2?: list<string>} $root */
            $root = $config['root'];
            $query->addFilter(new RootFilter($root[0], $root[1], $root[2] ?? []));
        }

        if (null !== $config['page'] && null !== $config['page_size']) {
            $query->limit($config['page_size'], ($config['page'] - 1) * $config['page_size']);
        }

        $scope = $configuration->getReadScope();
        if (null !== $scope) {
            $query->constrain(static function (Query $query) use ($scope, $entity): void {
                $scope($query, $entity);
            });
        }

        return $query;
    }

    /**
     * Returns the last change of each field of a model, or its creation for a field never changed since, or null when
     * nothing was audited. Read the value of a field with Change::getValue($field), whatever the kind of the change (a
     * JSON field changed since gives its deep diff tree).
     *
     * Reads the entries that changed one of the fields when the database supports JSON search, otherwise scans the
     * entries of the model.
     *
     * @param list<string>         $fields
     * @param array<string, mixed> $options options of createQuery()
     *
     * @return array<string, ?Change>
     */
    public function getLastChanges(string $entity, int|string $id, array $fields, array $options = []): array
    {
        if ([] === $fields) {
            return [];
        }

        $last = array_fill_keys($fields, null);
        $changed = new ChangedFieldFilter($fields); // checks the field names whatever the database
        $query = $this->createQuery($entity, ['object_id' => (string) $id, 'page' => null, 'page_size' => null] + $options);
        // a legacy table not upgraded yet has no schema_version, which the filter reads: its entries are scanned
        if ($query->hasColumn('schema_version') && JsonPlatformHelper::isJsonSearchSupported($query->getConnection())) {
            $query->addFilter($changed);
        }

        $extractor = new ChangeExtractor([$entity => $fields]);
        $missing = array_fill_keys($fields, true);
        foreach ($query->iterate() as $row) {
            foreach ($extractor->extract($this->entry($row, $query, $entity)) as $change) {
                if (null !== $change->field && isset($missing[$change->field])) {
                    $last[$change->field] = $change;
                    unset($missing[$change->field]);
                }
            }

            if ([] === $missing) {
                return $last;
            }
        }

        // fields never changed: their value comes from the creation of the model
        $created = $this->createQuery($entity, ['object_id' => (string) $id, 'type' => TransactionType::Insert->value, 'page' => 1, 'page_size' => 1] + $options);
        foreach ($created->iterate() as $row) {
            foreach ($extractor->extract($this->entry($row, $created, $entity)) as $change) {
                if (\in_array($change->kind, [ChangeKind::Created, ChangeKind::Snapshot], true)) {
                    foreach (array_keys($missing) as $field) {
                        $last[$field] = $change;
                    }
                }
            }
        }

        return $last;
    }

    /**
     * Creates the query of the entries that changed a field, of one model or of all the models of a class (needs a
     * database that supports JSON search).
     *
     * @param array<string, mixed> $options options of createQuery()
     */
    public function getFieldHistory(string $entity, int|string|null $id, string $field, array $options = []): Query
    {
        return $this->createQuery($entity, ['object_id' => null === $id ? null : (string) $id, 'changed_field' => $field] + $options);
    }

    /**
     * Returns all audit entries of a transaction, indexed by entity FQCN.
     *
     * The entries written before schema v2 have no transaction_id: they are found by their legacy transaction_hash.
     *
     * @return array<string, Entry[]>
     */
    public function getAuditsByTransactionId(string $transactionId): array
    {
        $results = [];
        $entities = $this->provider->getConfiguration()->getEntities();

        foreach (array_keys($entities) as $entity) {
            if (!$this->provider->hasAuditTable($entity)) {
                continue;
            }

            try {
                $audits = $this->createQuery($entity, ['transaction_id' => $transactionId, 'page_size' => null])->execute();

                if ($this->hasLegacyTransactionHash($entity)) {
                    $query = $this->createQuery($entity, ['page_size' => null]);
                    $query->addFilter(new SimpleFilter(Query::LEGACY_TRANSACTION_HASH, $transactionId));
                    $query->addFilter(new NullFilter(Query::TRANSACTION_ID));
                    $audits = [...$audits, ...$query->execute()];
                }

                if ([] !== $audits) {
                    $results[$entity] = $audits;
                }
            } catch (AccessDeniedException) {
                // access denied — skip
            }
        }

        return $results;
    }

    /**
     * @return array<string, Entry[]>
     */
    #[\Deprecated(message: 'Use getAuditsByTransactionId() instead')]
    public function getAuditsByTransactionHash(string $transactionHash): array
    {
        return $this->getAuditsByTransactionId($transactionHash);
    }

    /**
     * Returns the history of an audit root (see #[AuditRoot]): the entries of the root itself and those of every model
     * indexed under it, most recent first. Each entry tells its model (Entry::$entity) and the path it was indexed
     * under (Entry::$rootPath, null for the entries of the root itself). The models the current user may not view are
     * skipped.
     *
     * @param list<string> $paths root paths to keep, all when empty
     *
     * @return list<Entry>
     */
    public function getAuditsByRoot(string $rootClass, int|string $rootId, array $paths = [], ?int $limit = null): array
    {
        $configuration = $this->provider->getConfiguration();
        \assert($configuration instanceof Configuration);

        $entries = [];
        if ([] === $paths && $this->provider->hasAuditTable($rootClass)) {
            try {
                $entries = $this->createQuery($rootClass, ['object_id' => (string) $rootId, 'page_size' => $limit])->execute();
            } catch (AccessDeniedException) {
                // access denied — skip
            }
        }

        foreach (array_keys($configuration->getEntities()) as $entity) {
            if (!$configuration->hasRoots((string) $entity) || !$this->provider->hasAuditTable((string) $entity)) {
                continue;
            }

            try {
                $query = $this->createQuery((string) $entity, ['root' => [$rootClass, $rootId, $paths], 'page_size' => $limit]);
                $entries = [...$entries, ...$query->execute()];
            } catch (AccessDeniedException) {
                // access denied — skip
            }
        }

        // an entry of the root itself may also be indexed under it (a "root_resolver" can return the model itself)
        $unique = [];
        foreach ($entries as $entry) {
            $unique[$entry->entity."\0".$entry->id] ??= $entry;
        }

        $entries = array_values($unique);
        usort($entries, static fn (Entry $a, Entry $b): int => strcmp($b->getSortKey(), $a->getSortKey()));

        return null === $limit ? $entries : \array_slice($entries, 0, $limit);
    }

    /**
     * Paginates query results.
     *
     * @return array{results: \ArrayIterator<int|string, Entry>, currentPage: int, hasPreviousPage: bool, hasNextPage: bool, previousPage: null|int, nextPage: null|int, numPages: int, haveToPaginate: bool, numResults: int, pageSize: int}
     *
     * @throws InvalidArgumentException when the page size is below 1
     */
    public function paginate(Query $query, int $page = 1, ?int $pageSize = null): array
    {
        $pageSize ??= $this->provider->getConfiguration()->getViewerPageSize();

        if ($pageSize < 1) {
            throw new InvalidArgumentException(\sprintf('The page size must be at least 1, %d given.', $pageSize));
        }

        $numResults = $query->count();
        $currentPage = max(1, $page);
        $hasPreviousPage = $currentPage > 1;
        $hasNextPage = ($currentPage * $pageSize) < $numResults;

        return [
            'results' => new \ArrayIterator($query->limit($pageSize, ($currentPage - 1) * $pageSize)->execute()),
            'currentPage' => $currentPage,
            'hasPreviousPage' => $hasPreviousPage,
            'hasNextPage' => $hasNextPage,
            'previousPage' => $hasPreviousPage ? $currentPage - 1 : null,
            'nextPage' => $hasNextPage ? $currentPage + 1 : null,
            'numPages' => (int) ceil($numResults / $pageSize),
            'haveToPaginate' => $numResults > $pageSize,
            'numResults' => $numResults,
            'pageSize' => $pageSize,
        ];
    }

    /**
     * Returns the entity table name.
     */
    public function getEntityTableName(string $entity): string
    {
        $entities = $this->provider->getConfiguration()->getEntities();

        return $entities[$entity]['table_name'] ?? '';
    }

    /**
     * Returns the audit table name for the given entity.
     */
    public function getEntityAuditTableName(string $entity): string
    {
        return $this->provider->getConfiguration()->getEntities()[$entity]['computed_audit_table_name'];
    }

    private function configureOptions(OptionsResolver $resolver): void
    {
        $resolver
            ->setDefaults([
                'type' => null,
                'object_id' => null,
                'blame_id' => null,
                'user_id' => null,
                'transaction_id' => null,
                'transaction_hash' => null,
                'changed_field' => null,
                'blame_origin' => null,
                'root' => null,
                'page' => 1,
                'page_size' => self::PAGE_SIZE,
            ])
            ->setAllowedTypes('type', ['null', 'string', 'array'])
            ->setAllowedTypes('object_id', ['null', 'int', 'string', 'array'])
            ->setAllowedTypes('blame_id', ['null', 'int', 'string', 'array'])
            ->setAllowedTypes('user_id', ['null', 'int', 'string', 'array'])
            ->setAllowedTypes('transaction_id', ['null', 'string', 'array'])
            ->setAllowedTypes('transaction_hash', ['null', 'string', 'array'])
            ->setDeprecated('transaction_hash', 'damienharper/auditor-eloquent-provider', '1.0', static fn (Options $options, mixed $value): string => null === $value ? '' : 'The "transaction_hash" option is deprecated, use "transaction_id" instead.')
            ->setAllowedTypes('changed_field', ['null', 'string', 'string[]'])
            ->setAllowedTypes('blame_origin', ['null', 'string', BlameOrigin::class, 'array'])
            ->setAllowedTypes('root', ['null', 'array'])
            ->setAllowedValues('root', static fn (?array $value): bool => null === $value || (\is_string($value[0] ?? null) && (\is_string($value[1] ?? null) || \is_int($value[1] ?? null)) && \is_array($value[2] ?? [])))
            ->setAllowedTypes('page', ['null', 'int'])
            ->setAllowedTypes('page_size', ['null', 'int'])
            ->setAllowedValues('page', static fn (?int $value): bool => null === $value || $value >= 1)
            ->setAllowedValues('page_size', static fn (?int $value): bool => null === $value || $value >= 1)
        ;
    }

    /**
     * @param array<string, mixed> $row raw row read by Query::iterate()
     */
    private function entry(array $row, Query $query, string $entity): Entry
    {
        \assert(\is_string($row['created_at']));
        $row['created_at'] = new \DateTimeImmutable($row['created_at'], $query->getTimezone());
        $row['entity'] = $entity;

        return Entry::fromArray($row);
    }

    /**
     * Tells whether the audit table of an entity still has the legacy transaction_hash column (read once per table:
     * an audit table keeps it once upgraded).
     */
    private function hasLegacyTransactionHash(string $entity): bool
    {
        $storageService = $this->provider->getStorageServiceForEntity($entity);
        $connection = $storageService->getConnection();
        $table = $this->getEntityAuditTableName($entity);

        return $this->legacyTransactionHash[$connection->getName().'.'.$table] ??= $connection->getSchemaBuilder()->hasColumn($table, Query::LEGACY_TRANSACTION_HASH);
    }

    private function checkAuditable(string $entity): void
    {
        if (!$this->provider->isAuditable($entity)) {
            throw new InvalidArgumentException('Entity '.$entity.' is not auditable.');
        }

        if (!$this->provider->hasAuditTable($entity)) {
            throw new InvalidArgumentException('Entity '.$entity.' has no audit table ("skip_disabled_entities" option).');
        }
    }

    private function checkRoles(string $entity, string $scope): void
    {
        $roleChecker = $this->provider->getAuditor()->getConfiguration()->getRoleChecker();

        if (null === $roleChecker || $roleChecker($entity, $scope)) {
            return;
        }

        throw new AccessDeniedException('You are not allowed to access audits of "'.$entity.'" entity.');
    }
}
