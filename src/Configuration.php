<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Eloquent;

use DH\Auditor\Exception\InvalidArgumentException;
use DH\Auditor\Integrity\CheckpointSigner;
use DH\Auditor\Integrity\Timestamp\TimestampAuthorityInterface;
use DH\Auditor\Integrity\Timestamp\TimestampVerifier;
use DH\Auditor\Masking\MaskStrategy;
use DH\Auditor\Provider\ConfigurationInterface;
use DH\Auditor\Provider\Eloquent\Auditing\Attribute\AttributeLoader;
use DH\Auditor\Provider\Eloquent\Persistence\Reader\Query;
use DH\Auditor\Provider\Eloquent\Persistence\Reader\Reader;
use DH\Auditor\Provider\Eloquent\Tests\ConfigurationTest;
use Illuminate\Database\Eloquent\Model;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * @see ConfigurationTest
 */
final class Configuration implements ConfigurationInterface
{
    /**
     * Value of the "batch_size" option that buffers the audit entries unless something can read their id.
     */
    public const string BATCH_SIZE_AUTO = 'auto';

    /**
     * Batch size of the "auto" value.
     */
    public const int AUTO_BATCH_SIZE = 500;

    /** `direct_queries`: the INSERT, UPDATE and DELETE statements run without model event are left alone. */
    public const string DIRECT_QUERIES_IGNORE = 'ignore';

    /** `direct_queries`: a warning is logged for each INSERT, UPDATE or DELETE statement that changed an audited table without model event. */
    public const string DIRECT_QUERIES_WARN = 'warn';

    /** `direct_queries`: the changes of the INSERT, UPDATE and DELETE statements run without model event are audited. */
    public const string DIRECT_QUERIES_AUDIT = 'audit';

    /** `direct_queries_unsupported`: a statement that cannot be audited is refused. */
    public const string DIRECT_QUERIES_UNSUPPORTED_THROW = 'throw';

    /** `direct_queries_unsupported`: a statement that cannot be audited runs without audit, and a warning is logged. */
    public const string DIRECT_QUERIES_UNSUPPORTED_LOG = 'log';

    private const array DIRECT_QUERIES = [self::DIRECT_QUERIES_IGNORE, self::DIRECT_QUERIES_WARN, self::DIRECT_QUERIES_AUDIT];

    private ?EloquentProvider $provider = null;

    private readonly string $tablePrefix;

    private readonly string $tableSuffix;

    /**
     * @var array<string>
     */
    private readonly array $ignoredColumns;

    private ?array $entities = null;

    private bool $initialized = false;

    private bool $isViewerEnabled;

    private int $viewerPageSize;

    /**
     * @var null|callable
     */
    private $storageMapper;

    private array $attributeLoaded = [];

    /**
     * Key of the MaskStrategy::KeyedHash hashes of the #[Mask] fields.
     */
    private ?string $maskSecret;

    private readonly bool $fullSnapshotOnRemove;

    private readonly bool $skipDisabledEntities;

    /**
     * Entities disabled by their configuration (before any runtime change), when "skip_disabled_entities" is on.
     *
     * @var null|array<string, true>
     */
    private ?array $skippedEntities = null;

    /**
     * @var null|callable(Model): array<string>
     */
    private $ignoredColumnsResolver;

    /**
     * @var null|callable(Model): (null|string|\Stringable)
     */
    private $entityLabelResolver;

    /**
     * @var null|callable(Model): mixed
     */
    private $rootResolver;

    /**
     * @var null|callable(Query, string): void
     */
    private $readScope;

    private readonly int $batchSize;

    private readonly bool $batchSizeAuto;

    private readonly bool $compression;

    /** @var self::DIRECT_QUERIES_AUDIT|self::DIRECT_QUERIES_IGNORE|self::DIRECT_QUERIES_WARN */
    private readonly string $directQueries;

    private readonly int $directQueriesMaxRows;

    /** @var self::DIRECT_QUERIES_UNSUPPORTED_* */
    private readonly string $directQueriesUnsupported;

    private readonly bool $integrity;

    private ?CheckpointSigner $checkpointSigner = null;

    /**
     * @var list<TimestampAuthorityInterface>
     */
    private readonly array $timestampAuthorities;

    /**
     * @var list<string>
     */
    private readonly array $timestampTrustedCertificates;

    /**
     * @var list<string>
     */
    private readonly array $timestampUntrustedCertificates;

    /**
     * Whether each audit table is chained, by lowercased table name (see getChainedAuditTables()).
     *
     * @var null|array<string, bool>
     */
    private ?array $chainedAuditTables = null;

    public function __construct(array $options)
    {
        $resolver = new OptionsResolver();
        $this->configureOptions($resolver);
        $config = $resolver->resolve($options);

        $this->tablePrefix = $config['table_prefix'];
        $this->tableSuffix = $config['table_suffix'];
        $this->ignoredColumns = $config['ignored_columns'];

        if (isset($config['entities']) && !empty($config['entities'])) {
            foreach ($config['entities'] as $auditedEntity => $entityOptions) {
                $this->entities[$auditedEntity] = $entityOptions;
            }
        }

        $this->isViewerEnabled = self::isViewerEnabledInConfig($config['viewer']);
        $this->viewerPageSize = self::getViewerPageSizeFromConfig($config['viewer']);
        $this->storageMapper = $config['storage_mapper'];
        $this->maskSecret = $config['mask_secret'];
        $this->fullSnapshotOnRemove = $config['full_snapshot_on_remove'];
        $this->skipDisabledEntities = $config['skip_disabled_entities'];
        $this->ignoredColumnsResolver = $config['ignored_columns_resolver'];
        $this->entityLabelResolver = $config['entity_label_resolver'];
        $this->readScope = $config['read_scope'];
        $this->rootResolver = $config['root_resolver'];
        $this->batchSizeAuto = self::BATCH_SIZE_AUTO === $config['batch_size'];
        $this->batchSize = \is_int($config['batch_size']) ? $config['batch_size'] : self::AUTO_BATCH_SIZE;
        $this->compression = $config['compression'];
        $this->directQueries = $config['direct_queries'];
        $this->directQueriesMaxRows = $config['direct_queries_max_rows'];
        $this->directQueriesUnsupported = $config['direct_queries_unsupported'];
        $this->integrity = $config['integrity'];
        $this->timestampAuthorities = array_values($config['integrity_timestamp_authorities']);
        $this->timestampTrustedCertificates = array_values($config['integrity_timestamp_trusted_certificates']);
        $this->timestampUntrustedCertificates = array_values($config['integrity_timestamp_untrusted_certificates']);

        /** @var list<string> $verifyKeys */
        $verifyKeys = array_values($config['integrity_verify_keys']);
        if (null !== $config['integrity_signing_key'] || [] !== $verifyKeys) {
            // a malformed key fails when the provider is configured, not at the first checkpoint
            $this->checkpointSigner = new CheckpointSigner($config['integrity_signing_key'], $verifyKeys);
        }
    }

    public static function isViewerEnabledInConfig(mixed $config): bool
    {
        if (\is_array($config)) {
            if (!\array_key_exists('enabled', $config) || !\is_bool($config['enabled'])) {
                return false;
            }

            return $config['enabled'];
        }

        // a value that is neither a bool nor an array disables the viewer
        return \is_bool($config) && $config;
    }

    /**
     * @throws InvalidArgumentException when the page size is below 1
     */
    public static function getViewerPageSizeFromConfig(mixed $config): int
    {
        $pageSize = \is_array($config) ? $config['page_size'] ?? null : $config;

        return \is_int($pageSize) ? self::checkViewerPageSize($pageSize) : Reader::PAGE_SIZE;
    }

    /**
     * @param array<int|string, mixed> $entities
     */
    public function setEntities(array $entities): self
    {
        $this->entities = $entities;
        $this->initialized = false;
        $this->skippedEntities = null;
        $this->chainedAuditTables = null;
        // the attributes are merged again with the new configuration
        $this->attributeLoaded = [];

        return $this;
    }

    public function enableViewer(): self
    {
        $this->isViewerEnabled = true;

        return $this;
    }

    public function disableViewer(): self
    {
        $this->isViewerEnabled = false;

        return $this;
    }

    public function isViewerEnabled(): bool
    {
        return $this->isViewerEnabled;
    }

    /**
     * @throws InvalidArgumentException when the page size is below 1
     */
    public function setViewerPageSize(int $pageSize): self
    {
        $this->viewerPageSize = self::checkViewerPageSize($pageSize);

        return $this;
    }

    public function getViewerPageSize(): int
    {
        return $this->viewerPageSize;
    }

    public function getTablePrefix(): string
    {
        return $this->tablePrefix;
    }

    public function getTableSuffix(): string
    {
        return $this->tableSuffix;
    }

    /**
     * @return array<string>
     */
    public function getIgnoredColumns(): array
    {
        return $this->ignoredColumns;
    }

    /**
     * Sets the callable that returns, for a given model, the attributes that are not audited
     * (see IgnoredColumnsResolverInterface), or removes it with null.
     *
     * @param null|callable(Model): array<string> $resolver
     */
    public function setIgnoredColumnsResolver(?callable $resolver): self
    {
        $this->ignoredColumnsResolver = $resolver;

        return $this;
    }

    public function getIgnoredColumnsResolver(): ?callable
    {
        return $this->ignoredColumnsResolver;
    }

    /**
     * Returns the attributes of $model that the "ignored_columns_resolver" ignores ([] without resolver).
     *
     * @return list<string>
     *
     * @throws \UnexpectedValueException when the resolver does not return a list of attribute names
     */
    public function resolveIgnoredColumns(Model $model): array
    {
        if (null === $this->ignoredColumnsResolver) {
            return [];
        }

        $resolved = ($this->ignoredColumnsResolver)($model);
        if (!\is_array($resolved)) {
            throw new \UnexpectedValueException(\sprintf('The ignored columns resolver must return an array of attribute names, %s returned for "%s".', get_debug_type($resolved), $model::class));
        }

        $columns = [];
        foreach ($resolved as $column) {
            if (!\is_string($column)) {
                throw new \UnexpectedValueException(\sprintf('The ignored columns resolver must return an array of attribute names, an array holding %s returned for "%s".', get_debug_type($column), $model::class));
            }

            $columns[] = $column;
        }

        return $columns;
    }

    /**
     * Sets the callable that builds the label of a model written in the "source" and "target" blocks of the diffs
     * (see EntityLabelResolverInterface), or removes it with null.
     *
     * @param null|callable(Model): (null|string|\Stringable) $resolver
     */
    public function setEntityLabelResolver(?callable $resolver): self
    {
        $this->entityLabelResolver = $resolver;

        return $this;
    }

    public function getEntityLabelResolver(): ?callable
    {
        return $this->entityLabelResolver;
    }

    /**
     * Sets the callable applied to every query the reader creates, to restrict what can be read (for instance, the
     * entries of the current tenant), or removes it with null. It receives the query and the FQCN of the model it
     * reads, and can add filters to the query.
     *
     * @param null|callable(Query, string): void $scope
     */
    public function setReadScope(?callable $scope): self
    {
        $this->readScope = $scope;

        return $this;
    }

    /**
     * @return null|callable(Query, string): void
     */
    public function getReadScope(): ?callable
    {
        return $this->readScope;
    }

    /**
     * Whether the removal of a model records the values of all its audited attributes (as "old", with a null
     * "new"), so that what was deleted can be read from the audit log alone. By default, a removal only records
     * the summary of the model (its key, class, label and table).
     */
    public function isFullSnapshotOnRemoveEnabled(): bool
    {
        return $this->fullSnapshotOnRemove;
    }

    /**
     * Whether entities disabled by their configuration (e.g. #[Auditable(enabled: false)]) get no audit table.
     *
     * By default, such entities still get an audit table, since auditing can be enabled for them at runtime with
     * enableAuditFor(). With this option, SchemaManager::updateAuditSchema() skips them, and enableAuditFor()
     * refuses to enable them.
     */
    public function isSkipDisabledEntitiesEnabled(): bool
    {
        return $this->skipDisabledEntities;
    }

    /**
     * Whether the given entity has no audit table: "skip_disabled_entities" is on and the entity is disabled by its
     * configuration. Runtime changes made with enableAuditFor() / disableAuditFor() do not change the answer.
     */
    public function isAuditTableSkipped(string $entity): bool
    {
        if (!$this->skipDisabledEntities) {
            return false;
        }

        return isset($this->getSkippedEntities()[$entity]);
    }

    public function getEntities(): array
    {
        if ($this->initialized && null !== $this->entities) {
            return $this->entities;
        }

        if (null !== $this->entities && $this->provider instanceof EloquentProvider) {
            // Load PHP attributes for entities not yet loaded
            $pending = array_values(array_diff(array_keys($this->entities), array_keys($this->attributeLoaded)));
            if ([] !== $pending) {
                // loadAttributes() calls setEntities(), which resets $attributeLoaded and the skipped entities (the merged
                // configuration is the same, a snapshot taken before a runtime change must survive)
                $loaded = $this->attributeLoaded;
                $skipped = $this->skippedEntities;
                $this->provider->loadAttributes($pending, $this->entities);
                $this->attributeLoaded = $loaded + array_fill_keys($pending, true);
                $this->skippedEntities = $skipped;
            }

            // Compute table names for each entity
            foreach (array_keys($this->entities) as $entity) {
                if (isset($this->entities[$entity]['computed_audit_table_name'])) {
                    continue;
                }

                if (!class_exists($entity)) {
                    continue;
                }

                if (!is_subclass_of($entity, Model::class)) {
                    continue;
                }

                $model = new $entity();
                $tableName = $model->getTable();
                $this->entities[$entity]['table_name'] = $tableName;
                $this->entities[$entity]['computed_audit_table_name'] = $this->computeAuditTableName($tableName);
            }

            $this->validateMasks();
            $this->initialized = true;
        }

        return $this->entities ?? [];
    }

    /**
     * Audit root paths of an entity (#[AuditRoot] and the "roots" entity option), such as ["post", "comment.post"].
     *
     * @return list<string>
     */
    public function getRoots(string $entity): array
    {
        $roots = $this->getEntities()[$entity]['roots'] ?? [];
        if (!\is_array($roots)) {
            return [];
        }

        // the paths are validated when they are followed (see RootResolver)
        return array_values(array_unique(array_filter($roots, \is_string(...))));
    }

    /**
     * Tells whether an entity declares audit roots, or whether any entity does when $entity is null. A root resolver
     * counts for every entity.
     */
    public function hasRoots(?string $entity = null): bool
    {
        if (null !== $this->rootResolver) {
            return true;
        }

        if (null !== $entity) {
            return [] !== $this->getRoots($entity);
        }

        return array_any(array_keys($this->getEntities()), fn (int|string $class): bool => [] !== $this->getRoots((string) $class));
    }

    /**
     * Name of the table that indexes the audit entries under their roots (one per storage).
     */
    public function getRootIndexTableName(): string
    {
        return $this->tablePrefix.'audit_root';
    }

    /**
     * Sets the callable that returns extra audit roots of a model, as path or role => root model (null roots are
     * skipped), or removes it with null.
     *
     * @param null|callable(Model): mixed $resolver
     */
    public function setRootResolver(?callable $resolver): self
    {
        $this->rootResolver = $resolver;

        return $this;
    }

    public function getRootResolver(): ?callable
    {
        return $this->rootResolver;
    }

    /**
     * Returns the roots the "root_resolver" gives for $model, as path or role => root model.
     *
     * @return array<string, Model>
     *
     * @throws \UnexpectedValueException when the resolver does not return an array of models keyed by string
     */
    public function resolveRoots(Model $model): array
    {
        if (null === $this->rootResolver) {
            return [];
        }

        $resolved = ($this->rootResolver)($model);
        if (!\is_array($resolved)) {
            throw new \UnexpectedValueException(\sprintf('The root resolver must return an array of root models keyed by path, %s returned for "%s".', get_debug_type($resolved), $model::class));
        }

        $roots = [];
        foreach ($resolved as $path => $root) {
            if (null === $root) {
                continue;
            }

            if (!\is_string($path) || '' === $path || !$root instanceof Model) {
                throw new \UnexpectedValueException(\sprintf('The root resolver must return an array of root models keyed by path, an entry %s => %s returned for "%s".', get_debug_type($path), get_debug_type($root), $model::class));
            }

            $roots[$path] = $root;
        }

        return $roots;
    }

    /**
     * #[Mask] fields of an entity and their strategy (the "masks" entity option, field => strategy).
     *
     * @return array<string, MaskStrategy>
     */
    public function getMasks(string $entity): array
    {
        $masks = $this->getEntities()[$entity]['masks'] ?? [];
        if (!\is_array($masks)) {
            return [];
        }

        $strategies = [];
        foreach ($masks as $field => $strategy) {
            if (!\is_string($field)) {
                continue;
            }

            if ($strategy instanceof MaskStrategy) {
                $strategies[$field] = $strategy;
            } elseif (\is_string($strategy)) {
                $strategies[$field] = MaskStrategy::from($strategy);
            }
        }

        return $strategies;
    }

    public function setMaskSecret(?string $maskSecret): self
    {
        $this->maskSecret = $maskSecret;
        // the masks are validated again with the new secret
        $this->initialized = false;

        return $this;
    }

    /**
     * Key of the MaskStrategy::KeyedHash hashes of the #[Mask] fields.
     */
    public function getMaskSecret(): ?string
    {
        return $this->maskSecret;
    }

    /**
     * Number of buffered audit entries that triggers writing them with multi-row INSERT statements.
     *
     * 0 writes each audit entry with its own INSERT, as soon as it is produced. A positive value buffers the audit
     * entries of the transaction being committed and writes them with multi-row INSERT statements right before the
     * COMMIT, or as soon as this many entries are buffered; a statement holds at most the per-platform limit of rows.
     * With "auto" (the default), this returns AUTO_BATCH_SIZE even when the provider writes the entries one by one
     * because something can read their id: isBatchSizeAuto() tells the two cases apart, and the provider decides at
     * each database transaction.
     */
    public function getBatchSize(): int
    {
        return $this->batchSize;
    }

    /**
     * Whether `batch_size` is "auto" (the default): the audit entries of a transaction are buffered by batches of
     * AUTO_BATCH_SIZE unless a LifecycleEvent listener runs after the auditor's subscriber, or a storage provider is
     * registered after this one, since they could read the id of a persisted entry; they are written one by one then.
     */
    public function isBatchSizeAuto(): bool
    {
        return $this->batchSizeAuto;
    }

    /**
     * Whether the large JSON columns of audit tables (diffs, extra_data) are stored compressed.
     *
     * Only effective on MariaDB, where these columns are declared with the COMPRESSED attribute (transparent column
     * compression). Ignored on other platforms: PostgreSQL already compresses large values (TOAST), MySQL and SQLite
     * have no column-level compression.
     */
    public function isCompressionEnabled(): bool
    {
        return $this->compression;
    }

    /**
     * What is done with the INSERT, UPDATE and DELETE statements run on the tables of the audited models without the model
     * events the auditor hears (query builder, relations, raw SQL, models saved quietly): left alone ("ignore", the
     * default), reported by a warning when they change rows ("warn"), or audited ("audit").
     *
     * With $entity, the "direct_queries" option of this model when set, the one of the provider otherwise.
     *
     * @return self::DIRECT_QUERIES_AUDIT|self::DIRECT_QUERIES_IGNORE|self::DIRECT_QUERIES_WARN
     *
     * @throws InvalidArgumentException when the option of the model is not one of the values above
     */
    public function getDirectQueries(?string $entity = null): string
    {
        // not getEntities(): the attributes and the audit table names are read when they are needed
        $options = null === $entity ? null : $this->entities[$entity] ?? null;
        if (null !== $entity && !isset($options['direct_queries']) && null !== $options && !isset($this->attributeLoaded[$entity])) {
            $options = new AttributeLoader()->load([$entity], [$entity => $options])[$entity] ?? $options;
        }

        $directQueries = \is_array($options) ? ($options['direct_queries'] ?? null) : null;
        if (null !== $directQueries && !\in_array($directQueries, self::DIRECT_QUERIES, true)) {
            throw new InvalidArgumentException(\sprintf('Model "%s": "direct_queries" must be one of "%s", or null.', $entity, implode('", "', self::DIRECT_QUERIES)));
        }

        return $directQueries ?? $this->directQueries;
    }

    /**
     * Rows an INSERT, UPDATE or DELETE statement may change when its changes are audited ("direct_queries": "audit"): a
     * statement that changes more cannot be audited (see getDirectQueriesUnsupported()).
     */
    public function getDirectQueriesMaxRows(): int
    {
        return $this->directQueriesMaxRows;
    }

    /**
     * What is done with an INSERT, UPDATE or DELETE statement that cannot be audited ("direct_queries": "audit"): refused
     * ("throw", the default), or run without audit and reported by a warning ("log").
     *
     * @return self::DIRECT_QUERIES_UNSUPPORTED_*
     */
    public function getDirectQueriesUnsupported(): string
    {
        return $this->directQueriesUnsupported;
    }

    /**
     * Whether the direct queries of a model at least are not left alone, disabled models included.
     *
     * @throws InvalidArgumentException when the option of a model is not a known value
     */
    public function watchesDirectQueries(): bool
    {
        $modes = \array_map(fn (int|string $entity): string => $this->getDirectQueries((string) $entity), array_keys($this->entities ?? []));

        return [] !== array_diff([$this->directQueries, ...$modes], [self::DIRECT_QUERIES_IGNORE]);
    }

    /**
     * Whether the audit entries of a model are chained (see docs/providers/eloquent/integrity.md): its "integrity"
     * option (#[Auditable(integrity: …)] or the model configuration) when set, the "integrity" option of the provider
     * otherwise. Models sharing an audit table must agree: getChainedAuditTables() refuses otherwise.
     *
     * @throws InvalidArgumentException when the option of the model is neither a boolean nor null
     */
    public function isIntegrityEnabled(string $entity): bool
    {
        $options = $this->getEntities()[$entity] ?? null;
        $integrity = \is_array($options) ? ($options['integrity'] ?? null) : null;
        if (null !== $integrity && !\is_bool($integrity)) {
            throw new InvalidArgumentException(\sprintf('Model "%s": "integrity" must be a boolean or null, %s given.', $entity, get_debug_type($integrity)));
        }

        return $integrity ?? $this->integrity;
    }

    /**
     * Whether an audit table (a name as computeAuditTableName() returns it) is chained.
     *
     * @throws InvalidArgumentException when models sharing the table do not agree
     */
    public function isChainedAuditTable(string $auditTable): bool
    {
        return $this->getChainedAuditTables()[mb_strtolower($auditTable)] ?? false;
    }

    /**
     * Whether each audit table of the configured models is chained, by lowercased table name.
     *
     * @return array<string, bool>
     *
     * @throws InvalidArgumentException when models sharing an audit table do not agree
     */
    public function getChainedAuditTables(): array
    {
        if (null !== $this->chainedAuditTables) {
            return $this->chainedAuditTables;
        }

        $tables = [];
        $owners = [];
        foreach ($this->getEntities() as $entity => $options) {
            $auditTable = \is_array($options) ? ($options['computed_audit_table_name'] ?? null) : null;
            if (!\is_string($auditTable) || '' === $auditTable || $this->isAuditTableSkipped((string) $entity)) {
                continue;
            }

            $key = mb_strtolower($auditTable);
            $chained = $this->isIntegrityEnabled((string) $entity);
            if (isset($tables[$key]) && $tables[$key] !== $chained) {
                throw new InvalidArgumentException(\sprintf('"%s" and "%s" share the audit table "%s" but not the same "integrity" option: a table is chained for all its models or for none.', $owners[$key], $entity, $auditTable));
            }

            $tables[$key] = $chained;
            $owners[$key] = (string) $entity;
        }

        // computed once the models are known: before that, the table names are not
        if ($this->initialized) {
            $this->chainedAuditTables = $tables;
        }

        return $tables;
    }

    /**
     * Whether an audit table is chained, model option included.
     */
    public function hasIntegrity(): bool
    {
        return \in_array(true, $this->getChainedAuditTables(), true);
    }

    /**
     * Signs and verifies the checkpoints, null without signing nor verify key.
     */
    public function getCheckpointSigner(): ?CheckpointSigner
    {
        return $this->checkpointSigner;
    }

    /**
     * The authorities that timestamp the checkpoints (see docs/providers/eloquent/integrity.md).
     *
     * @return list<TimestampAuthorityInterface>
     */
    public function getTimestampAuthorities(): array
    {
        return $this->timestampAuthorities;
    }

    /**
     * Verifies the timestamps of the checkpoints against the trusted certificates; null without ext-openssl, unless
     * trusted certificates are configured: they are never skipped.
     *
     * @throws \LogicException when trusted certificates are configured without ext-openssl
     */
    public function getTimestampVerifier(): ?TimestampVerifier
    {
        return [] !== $this->timestampTrustedCertificates || \extension_loaded('openssl') ? new TimestampVerifier($this->timestampTrustedCertificates, $this->timestampUntrustedCertificates) : null;
    }

    /**
     * Name of the table that holds the head of the chain of each chained audit table (one per storage).
     */
    public function getChainTableName(): string
    {
        return $this->tablePrefix.'audit_chain';
    }

    /**
     * Name of the table of the integrity checkpoints (one per storage).
     */
    public function getCheckpointTableName(): string
    {
        return $this->tablePrefix.'audit_checkpoint';
    }

    /**
     * Name of the table of the verification records (one per storage, see DH\Auditor\Integrity\VerificationRecord).
     */
    public function getVerificationTableName(): string
    {
        return $this->tablePrefix.'audit_verification';
    }

    public function computeAuditTableName(string $tableName): string
    {
        return $this->tablePrefix.$tableName.$this->tableSuffix;
    }

    /**
     * @throws \LogicException when the entity has no audit table (see isAuditTableSkipped())
     */
    public function enableAuditFor(string $entity): self
    {
        if ($this->isAuditTableSkipped($entity)) {
            throw new \LogicException(\sprintf('Auditing cannot be enabled for "%s": it is disabled by its configuration and has no audit table since the "skip_disabled_entities" option is on.', $entity));
        }

        if (isset($this->getEntities()[$entity])) {
            $this->entities[$entity]['enabled'] = true;
        }

        return $this;
    }

    public function disableAuditFor(string $entity): self
    {
        if ($this->skipDisabledEntities) {
            // snapshot the configured state before changing it
            $this->getSkippedEntities();
        }

        if (isset($this->getEntities()[$entity])) {
            $this->entities[$entity]['enabled'] = false;
        }

        return $this;
    }

    public function setStorageMapper(callable $mapper): self
    {
        $this->storageMapper = $mapper;

        return $this;
    }

    /**
     * @return null|callable|string
     */
    public function getStorageMapper(): mixed
    {
        return $this->storageMapper;
    }

    public function getProvider(): ?EloquentProvider
    {
        return $this->provider;
    }

    public function setProvider(EloquentProvider $provider): void
    {
        $this->provider = $provider;
        $this->initialized = false;
        $this->chainedAuditTables = null;
    }

    /**
     * @return array<string, true>
     */
    private function getSkippedEntities(): array
    {
        if (null !== $this->skippedEntities) {
            return $this->skippedEntities;
        }

        // the configuration merged with the attributes: read by the provider once it is set, read here before (so that
        // a runtime change made before the provider is set is not taken for the configured state)
        $entities = $this->provider instanceof EloquentProvider
            ? $this->getEntities()
            : new AttributeLoader()->load(\array_map(\strval(...), array_keys($this->entities ?? [])), $this->entities ?? []);

        $skipped = [];
        foreach ($entities as $entity => $options) {
            if (\is_array($options) && \array_key_exists('enabled', $options) && false === $options['enabled']) {
                $skipped[(string) $entity] = true;
            }
        }

        return $this->skippedEntities = $skipped;
    }

    private function configureOptions(OptionsResolver $resolver): void
    {
        $resolver
            ->setDefaults([
                'table_prefix' => '',
                'table_suffix' => '_audit',
                'ignored_columns' => [],
                'entities' => [],
                'viewer' => true,
                'storage_mapper' => null,
                'mask_secret' => null,
                'full_snapshot_on_remove' => false,
                'skip_disabled_entities' => false,
                'ignored_columns_resolver' => null,
                'entity_label_resolver' => null,
                'read_scope' => null,
                'root_resolver' => null,
                'batch_size' => self::BATCH_SIZE_AUTO,
                'compression' => false,
                'direct_queries' => self::DIRECT_QUERIES_IGNORE,
                'direct_queries_max_rows' => 1_000,
                'direct_queries_unsupported' => self::DIRECT_QUERIES_UNSUPPORTED_THROW,
                'integrity' => false,
                'integrity_signing_key' => null,
                'integrity_verify_keys' => [],
                'integrity_timestamp_authorities' => [],
                'integrity_timestamp_trusted_certificates' => [],
                'integrity_timestamp_untrusted_certificates' => [],
            ])
            ->setAllowedTypes('table_prefix', 'string')
            ->setAllowedTypes('table_suffix', 'string')
            ->setAllowedTypes('ignored_columns', 'array')
            ->setAllowedTypes('entities', 'array')
            ->setAllowedTypes('viewer', ['bool', 'array'])
            ->setAllowedTypes('storage_mapper', ['null', 'string', 'callable'])
            ->setAllowedTypes('mask_secret', ['null', 'string'])
            ->setAllowedTypes('full_snapshot_on_remove', 'bool')
            ->setAllowedTypes('skip_disabled_entities', 'bool')
            ->setAllowedTypes('ignored_columns_resolver', ['null', 'callable'])
            ->setAllowedTypes('entity_label_resolver', ['null', 'callable'])
            ->setAllowedTypes('read_scope', ['null', 'callable'])
            ->setAllowedTypes('root_resolver', ['null', 'callable'])
            ->setAllowedTypes('batch_size', ['int', 'string'])
            ->setAllowedValues('batch_size', static fn (int|string $value): bool => \is_int($value) ? $value >= 0 : self::BATCH_SIZE_AUTO === $value)
            ->setAllowedTypes('compression', 'bool')
            ->setAllowedTypes('direct_queries', 'string')
            ->setAllowedValues('direct_queries', self::DIRECT_QUERIES)
            ->setAllowedTypes('direct_queries_max_rows', 'int')
            ->setAllowedValues('direct_queries_max_rows', static fn (int $value): bool => $value >= 1)
            ->setAllowedTypes('direct_queries_unsupported', 'string')
            ->setAllowedValues('direct_queries_unsupported', [self::DIRECT_QUERIES_UNSUPPORTED_THROW, self::DIRECT_QUERIES_UNSUPPORTED_LOG])
            ->setAllowedTypes('integrity', 'bool')
            ->setAllowedTypes('integrity_signing_key', ['null', 'string'])
            ->setAllowedTypes('integrity_verify_keys', 'string[]')
            ->setAllowedTypes('integrity_timestamp_authorities', TimestampAuthorityInterface::class.'[]')
            ->setAllowedTypes('integrity_timestamp_trusted_certificates', 'string[]')
            ->setAllowedTypes('integrity_timestamp_untrusted_certificates', 'string[]')
            // descriptions of the generated options table of docs/providers/eloquent/configuration.md
            ->setInfo('table_prefix', 'Prefix of the audit table names')
            ->setInfo('table_suffix', 'Suffix of the audit table names')
            ->setInfo('ignored_columns', 'Columns ignored in every model (see [Ignored Columns](#-ignored-columns))')
            ->setInfo('entities', 'Audited models and their options, keyed by class name (see [Model Configuration](#-model-configuration))')
            ->setInfo('viewer', 'Enables the audit viewer of an integration, or configures it (see [Viewer Configuration](#-viewer-configuration))')
            ->setInfo('storage_mapper', 'Callable, or class name of an invokable class without constructor arguments, choosing the storage service of a model; required with several storage services (see [Storage Mapper](#-storage-mapper))')
            ->setInfo('mask_secret', 'Key of the `#[Mask(strategy: MaskStrategy::KeyedHash)]` hashes (`setMaskSecret()` at runtime)')
            ->setInfo('full_snapshot_on_remove', 'Records every audited attribute of a removed model (see [Full Snapshot on Remove](#-full-snapshot-on-remove))')
            ->setInfo('skip_disabled_entities', 'No audit table for the models disabled by their configuration (see [Skipping Disabled Entities](#-skipping-disabled-entities))')
            ->setInfo('ignored_columns_resolver', 'Callable returning the attributes to ignore for a model (see [Ignoring Columns per Model Instance](#ignoring-columns-per-model-instance))')
            ->setInfo('entity_label_resolver', 'Callable building the label of a model written in the diffs (see [Model Labels](#-model-labels))')
            ->setInfo('read_scope', 'Callable applied to every query the reader creates, to restrict what can be read (see [Read scope](../../querying/index.md#-read-scope))')
            ->setInfo('root_resolver', 'Callable returning extra audit roots of a model (see [`#[AuditRoot]`](attributes.md#-auditroot))')
            ->setInfo('batch_size', "Rows buffered in a transaction before they are written with multi-row `INSERT` statements (0 or more), 0 for one `INSERT` per entry, `'auto'` for 500 unless something can read the `id` of an entry (see [Batch INSERT](#-batch-insert))")
            ->setInfo('compression', 'Stores the `diffs` and `extra_data` columns compressed, MariaDB only (see [Compression](#-compression))')
            ->setInfo('direct_queries', "What is done with the `INSERT`, `UPDATE` and `DELETE` statements that change the tables of the audited models without model event: `'ignore'`, `'warn'` (a warning is logged) or `'audit'` (their changes are audited) (see [Direct Queries](direct-queries.md))")
            ->setInfo('direct_queries_max_rows', "Rows a direct `INSERT`, `UPDATE` or `DELETE` statement may change with `direct_queries: 'audit'` (1 or more) (see [Direct Queries](direct-queries.md#-statements-that-cannot-be-audited))")
            ->setInfo('direct_queries_unsupported', "What is done with a direct statement that cannot be audited, with `direct_queries: 'audit'`: `'throw'` (refused) or `'log'` (run without audit, a warning is logged when it changed rows) (see [Direct Queries](direct-queries.md#-statements-that-cannot-be-audited))")
            ->setInfo('integrity', 'Chains the audit entries of every model, unless its own `integrity` option says otherwise, so that a modified, deleted or inserted entry is detected (see [Integrity](integrity.md))')
            ->setInfo('integrity_signing_key', 'Base64 encoded Ed25519 secret key signing the integrity checkpoints (see [Integrity](integrity.md#-signed-checkpoints))')
            ->setInfo('integrity_verify_keys', 'Base64 encoded Ed25519 public keys accepted when verifying the checkpoints, besides the one of the signing key (see [Integrity](integrity.md#-signed-checkpoints))')
            ->setInfo('integrity_timestamp_authorities', 'Authorities (`TimestampAuthorityInterface`, such as `Rfc3161TimestampAuthority`) that timestamp each checkpoint, through `IntegrityManager::timestamp()` (see [Integrity](integrity.md#-timestamps))')
            ->setInfo('integrity_timestamp_trusted_certificates', 'PEM files of the root certificates of the timestamp authorities, to verify the timestamps (see [Integrity](integrity.md#-timestamps))')
            ->setInfo('integrity_timestamp_untrusted_certificates', 'PEM files of intermediate certificates the timestamps do not include (see [Integrity](integrity.md#-timestamps))')
        ;
    }

    /**
     * The masks would only fail when the first change of the entity is recorded, after the change is written: they
     * fail when the entities are loaded (at the first event of an audited model) instead.
     *
     * @throws InvalidArgumentException when a strategy is unknown, or a "keyed_hash" mask has no mask secret
     */
    private function validateMasks(): void
    {
        foreach ($this->entities ?? [] as $entity => $options) {
            $masks = \is_array($options) ? $options['masks'] ?? [] : [];
            if (!\is_array($masks)) {
                throw new InvalidArgumentException(\sprintf('The "masks" option of "%s" must be an array of strategies indexed by field.', $entity));
            }

            foreach ($masks as $field => $strategy) {
                $strategy = \is_string($strategy) ? MaskStrategy::tryFrom($strategy) : $strategy;
                if (!\is_string($field) || !$strategy instanceof MaskStrategy) {
                    throw new InvalidArgumentException(\sprintf('The "masks" option of "%s" is invalid: the mask of "%s" is not a strategy ("%s").', $entity, $field, implode('", "', array_column(MaskStrategy::cases(), 'value'))));
                }

                if (MaskStrategy::KeyedHash === $strategy && (null === $this->maskSecret || '' === $this->maskSecret)) {
                    throw new InvalidArgumentException(\sprintf('"%s" has a #[Mask] field with the "keyed_hash" strategy, which needs the "mask_secret" option of the provider.', $entity));
                }
            }
        }
    }

    /**
     * @throws InvalidArgumentException when the page size is below 1
     */
    private static function checkViewerPageSize(int $pageSize): int
    {
        if ($pageSize < 1) {
            throw new InvalidArgumentException(\sprintf('The viewer page size must be at least 1, %d given.', $pageSize));
        }

        return $pageSize;
    }
}
