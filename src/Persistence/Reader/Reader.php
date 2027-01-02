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
use DH\Auditor\Integrity\IntegrityStatus;
use DH\Auditor\Model\Entry;
use DH\Auditor\Model\TransactionType;
use DH\Auditor\Provider\Eloquent\Configuration;
use DH\Auditor\Provider\Eloquent\EloquentProvider;
use DH\Auditor\Provider\Eloquent\Persistence\Helper\JsonPlatformHelper;
use DH\Auditor\Provider\Eloquent\Persistence\Integrity\IntegrityManager;
use DH\Auditor\Provider\Eloquent\Persistence\Reader\Filter\BlameOriginFilter;
use DH\Auditor\Provider\Eloquent\Persistence\Reader\Filter\ChangedFieldFilter;
use DH\Auditor\Provider\Eloquent\Persistence\Reader\Filter\CreatedAtFilter;
use DH\Auditor\Provider\Eloquent\Persistence\Reader\Filter\ExcludedObjectFilter;
use DH\Auditor\Provider\Eloquent\Persistence\Reader\Filter\FieldValueFilter;
use DH\Auditor\Provider\Eloquent\Persistence\Reader\Filter\ImpersonatorFilter;
use DH\Auditor\Provider\Eloquent\Persistence\Reader\Filter\JsonFilter;
use DH\Auditor\Provider\Eloquent\Persistence\Reader\Filter\NullFilter;
use DH\Auditor\Provider\Eloquent\Persistence\Reader\Filter\RootFilter;
use DH\Auditor\Provider\Eloquent\Persistence\Reader\Filter\SimpleFilter;
use DH\Auditor\Provider\Eloquent\Persistence\Reader\Filter\TransactionIdFilter;
use DH\Auditor\Reader\AuditReaderInterface;
use DH\Auditor\Reader\AuditStatisticsInterface;
use DH\Auditor\Reader\EntryCount;
use DH\Auditor\Reader\EntryCriteria;
use DH\Auditor\Reader\EntryPage;
use DH\Auditor\Reader\IntegrityStatusReaderInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Symfony\Component\OptionsResolver\Options;
use Symfony\Component\OptionsResolver\OptionsResolver;

final class Reader implements AuditReaderInterface, AuditStatisticsInterface, IntegrityStatusReaderInterface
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
        return $this->buildQuery($entity, $options, true);
    }

    /**
     * FQCNs of the audited models (with an audit table) whose "view" role the current user has, sorted.
     *
     * @return list<string>
     */
    public function getReadableEntities(): array
    {
        $roleChecker = $this->provider->getAuditor()->getConfiguration()->getRoleChecker();

        $entities = [];
        foreach (array_keys($this->provider->getConfiguration()->getEntities()) as $entity) {
            $entity = (string) $entity;
            if (!$this->provider->isAuditable($entity) || !$this->provider->hasAuditTable($entity)) {
                continue;
            }

            if (null !== $roleChecker && !$roleChecker($entity, Security::VIEW_SCOPE)) {
                continue;
            }

            $entities[] = $entity;
        }

        sort($entities);

        return $entities;
    }

    /**
     * The integrity status of the chained audit tables, by readable model (see IntegrityStatusReaderInterface); four
     * queries per chained table (IntegrityManager::getIntegrityStatus()). A table whose status cannot be read is left
     * out.
     *
     * @return array<string, IntegrityStatus>
     */
    public function getIntegrityStatuses(): array
    {
        $statuses = new IntegrityManager($this->provider)->getIntegrityStatuses($this->getReadableEntities());
        ksort($statuses, SORT_STRING);

        return $statuses;
    }

    /**
     * The integrity status of the audit table of $entity, null when it is not chained (see
     * IntegrityStatusReaderInterface); a failed query is an InvalidArgumentException.
     */
    public function getIntegrityStatus(string $entity): ?IntegrityStatus
    {
        $this->checkAuditable($entity);
        $this->checkRoles($entity, Security::VIEW_SCOPE);

        try {
            return new IntegrityManager($this->provider)->getIntegrityStatusOf($entity);
        } catch (InvalidArgumentException|QueryException $exception) {
            // the SQL of the failed query, or the entity of another storage whose table has the same name, stays in the
            // previous exception: the message may reach an agent
            throw new InvalidArgumentException(\sprintf('The integrity status of "%s" cannot be read.', $entity), 0, $exception);
        }
    }

    /**
     * A page of the entries matching $criteria, across audit tables, most recent first (see AuditReaderInterface).
     *
     * The "changedFields" criterion needs a database that supports JSON search, like the criteria on the
     * impersonator, the values of the fields and the extra data. Dates are compared to the microsecond.
     */
    public function find(EntryCriteria $criteria, int $limit = self::PAGE_SIZE, ?string $after = null): EntryPage
    {
        $page = $this->criteriaQuery($criteria)->fetch($limit, $after);

        return new EntryPage($page->entries, $page->hasMore ? $page->lastCursor : null);
    }

    /**
     * Number of entries and of actions matching $criteria (see AuditStatisticsInterface): an action that wrote in the
     * audit tables of several models is counted once (twice when these tables are stored on two connections).
     */
    public function count(EntryCriteria $criteria): EntryCount
    {
        $query = $this->criteriaQuery($criteria);
        // the actions first: what is written in the meantime only adds entries
        $actions = $query->countTransactions();
        $entities = $query->countByEntity();
        $entries = array_sum(array_column($entities, 'entries'));
        // the entities named but not read (a history of a root reads the entities with roots only) count nothing
        foreach ($criteria->entities ?? [] as $entity) {
            $entities[$entity] ??= ['entries' => 0, 'actions' => 0];
        }

        ksort($entities);

        // entries deleted in the meantime (retention) cannot leave more actions than entries
        return new EntryCount($entries, min($actions, $entries), $entities);
    }

    /**
     * Number of actions matching $criteria by day of their entries (see AuditStatisticsInterface): days as stored, in
     * the timezone of the auditor.
     *
     * @return array<string, int>
     */
    public function countActionsByDay(EntryCriteria $criteria): array
    {
        return $this->criteriaQuery($criteria)->countTransactionsByDay();
    }

    /**
     * Creates the query of the history of an audit root: the entries of the root itself and of the models indexed
     * under it (see #[AuditRoot]), most recent first.
     *
     * Only the "view" role of the root model is checked: reading the history of a root gives access to the entries of
     * the models indexed under it.
     *
     * Options:
     * - include: FQCNs of the models to read (all by default)
     * - paths: root paths to keep (all by default; the entries of the root itself are then left out)
     * - self: whether to read the entries of the root itself (true by default)
     * - type, blame_id, changed_field, blame_origin: same as createQuery()
     *
     * @param array<string, mixed> $options
     */
    public function createRootQuery(string $rootClass, int|string $rootId, array $options = []): RootQuery
    {
        if (!is_a($rootClass, Model::class, true)) {
            throw new InvalidArgumentException(\sprintf('"%s" is not an Eloquent model.', $rootClass));
        }

        $this->checkRoles($rootClass, Security::VIEW_SCOPE);

        $resolver = new OptionsResolver();
        $resolver
            ->setDefaults([
                'include' => null,
                'paths' => [],
                'self' => true,
                'type' => null,
                'blame_id' => null,
                'changed_field' => null,
                'blame_origin' => null,
            ])
            ->setAllowedTypes('include', ['null', 'string[]'])
            ->setAllowedTypes('paths', 'string[]')
            ->setAllowedTypes('self', 'bool')
            ->setAllowedTypes('type', ['null', 'string', 'array'])
            ->setAllowedTypes('blame_id', ['null', 'int', 'string', 'array'])
            ->setAllowedTypes('changed_field', ['null', 'string', 'string[]'])
            ->setAllowedTypes('blame_origin', ['null', 'string', BlameOrigin::class, 'array'])
        ;

        /** @var array{include: null|list<string>, paths: list<string>, self: bool, type: mixed, blame_id: mixed, changed_field: mixed, blame_origin: mixed} $config */
        $config = $resolver->resolve($options);

        $configuration = $this->provider->getConfiguration();
        \assert($configuration instanceof Configuration);
        $this->checkRootQueryOptions($configuration, $config['include'], $config['paths']);
        $queryOptions = [
            'type' => $config['type'],
            'blame_id' => $config['blame_id'],
            'changed_field' => $config['changed_field'],
            'blame_origin' => $config['blame_origin'],
            'page' => null,
            'page_size' => null,
        ];

        $paths = array_values($config['paths']);
        $sources = [];
        foreach (array_keys($configuration->getEntities()) as $entity) {
            $entity = (string) $entity;
            if (!$this->provider->isAuditable($entity) || !$this->provider->hasAuditTable($entity)) {
                continue;
            }

            if (null !== $config['include'] && !\in_array($entity, $config['include'], true)) {
                continue;
            }

            // entries of the root itself
            $self = $config['self'] && [] === $paths && $entity === $rootClass;
            if ($self) {
                $sources[] = ['entity' => $entity, 'query' => $this->buildQuery($entity, ['object_id' => (string) $rootId] + $queryOptions, false)];
            }

            // entries indexed under the root
            if ($configuration->hasRoots($entity)) {
                $query = $this->buildQuery($entity, $queryOptions, false);
                $query->addFilter(new RootFilter($rootClass, $rootId, $paths));
                if ($self) {
                    // the root itself may be indexed under itself (root_resolver): its entries are read above
                    $query->addFilter(new ExcludedObjectFilter((string) $rootId));
                }

                $sources[] = ['entity' => $entity, 'query' => $query];
            }
        }

        return new RootQuery($rootClass, (string) $rootId, $sources);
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

    /**
     * The query of the entries matching $criteria, across the audit tables, with the access rules applied.
     */
    private function criteriaQuery(EntryCriteria $criteria): RootQuery
    {
        $configuration = $this->provider->getConfiguration();
        \assert($configuration instanceof Configuration);
        $entities = null === $criteria->entities ? null : array_values(array_unique($criteria->entities));
        foreach ($entities ?? [] as $entity) {
            if (!\array_key_exists($entity, $configuration->getEntities())) {
                throw new InvalidArgumentException(\sprintf('Entity %s is not audited.', $entity));
            }

            $this->checkRoles($entity, Security::VIEW_SCOPE);
        }

        // only the models the current user can read: a root history would read the others too
        $entities ??= $this->getReadableEntities();
        $options = [
            'type' => [] === $criteria->types ? null : $criteria->types,
            'blame_id' => [] === $criteria->blameIds ? null : $criteria->blameIds,
            'changed_field' => [] === $criteria->changedFields ? null : $criteria->changedFields,
            'blame_origin' => [] === $criteria->origins ? null : $criteria->origins,
        ];

        if (null !== $criteria->rootClass && null !== $criteria->rootId) {
            foreach ($entities as $entity) {
                // the tables the history reads: the root's own (without root paths) and those of the models with roots
                if (($entity === $criteria->rootClass && [] === $criteria->rootPaths) || $configuration->hasRoots($entity)) {
                    $this->checkSchemaV2($entity, $this->buildQuery($entity, ['page' => null, 'page_size' => null], false));
                }
            }

            $query = $this->createRootQuery($criteria->rootClass, $criteria->rootId, [
                'include' => $entities,
                'paths' => $criteria->rootPaths,
            ] + $options);
        } else {
            $sources = [];
            foreach ($entities as $entity) {
                $query = $this->buildQuery($entity, [
                    'object_id' => $criteria->objectId,
                    'page' => null,
                    'page_size' => null,
                ] + $options, true);
                $this->checkSchemaV2($entity, $query);
                $sources[] = ['entity' => $entity, 'query' => $query];
            }

            $query = new RootQuery('', '', $sources);
        }

        if (null !== $criteria->transactionId) {
            $query->addFilter(new TransactionIdFilter($criteria->transactionId));
        }

        if ($criteria->since instanceof \DateTimeImmutable || $criteria->until instanceof \DateTimeImmutable) {
            $query->addFilter(new CreatedAtFilter($criteria->since, $criteria->until));
        }

        if ($criteria->anonymous) {
            $query->addFilter(new NullFilter(Query::USER_ID));
        }

        if ($criteria->isImpersonation()) {
            $query->addFilter(new ImpersonatorFilter($criteria->impersonatorId));
        }

        foreach ($criteria->fieldValues as $fieldValue) {
            $query->addFilter(new FieldValueFilter($fieldValue->field, $fieldValue->value, $fieldValue->side));
        }

        foreach ($criteria->extraData as $path => $value) {
            $query->addFilter(new JsonFilter('extra_data', $path, $value, '=', true));
        }

        return $query;
    }

    /**
     * @param array<string, mixed> $options
     */
    private function buildQuery(string $entity, array $options, bool $checkRoles): Query
    {
        $this->checkAuditable($entity);
        if ($checkRoles) {
            $this->checkRoles($entity, Security::VIEW_SCOPE);
        }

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
     * An unknown model in "include", or an unknown path in "paths", would silently read an empty history.
     *
     * @param null|list<string> $include
     * @param list<string>      $paths
     */
    private function checkRootQueryOptions(Configuration $configuration, ?array $include, array $paths): void
    {
        $entities = \array_map(\strval(...), array_keys($configuration->getEntities()));
        $unknown = array_diff($include ?? [], $entities);
        if ([] !== $unknown) {
            throw new InvalidArgumentException(\sprintf('Unknown audited models in "include": %s.', implode(', ', $unknown)));
        }

        // paths given by a root resolver are free keys: they cannot be checked
        if ([] === $paths || null !== $configuration->getRootResolver()) {
            return;
        }

        $declared = [];
        foreach ($entities as $entity) {
            $declared = [...$declared, ...$configuration->getRoots($entity)];
        }

        $unknown = array_diff($paths, $declared);
        if ([] !== $unknown) {
            throw new InvalidArgumentException(\sprintf('Unknown root paths in "paths": %s.', implode(', ', $unknown)));
        }
    }

    /**
     * find() merges audit tables by transaction id: a legacy table not upgraded yet has none.
     */
    private function checkSchemaV2(string $entity, Query $query): void
    {
        if (Query::LEGACY_TRANSACTION_HASH === $query->getTransactionColumn()) {
            throw new InvalidArgumentException(\sprintf('The audit table of %s is not upgraded to schema v2: run EloquentProvider::updateAuditSchema() to read it with find().', $entity));
        }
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
