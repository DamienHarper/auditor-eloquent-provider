<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Eloquent\Persistence\Schema;

use DH\Auditor\Exception\InvalidArgumentException;
use DH\Auditor\Provider\Eloquent\Auditing\Integrity\ChainHeads;
use DH\Auditor\Provider\Eloquent\Configuration;
use DH\Auditor\Provider\Eloquent\EloquentProvider;
use DH\Auditor\Provider\Eloquent\Persistence\Integrity\IntegrityManager;
use DH\Auditor\Provider\Eloquent\Service\StorageService;
use DH\Auditor\Provider\Eloquent\Tests\Persistence\Schema\SchemaManagerTest;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\MySqlConnection;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\ColumnDefinition;

/**
 * @see SchemaManagerTest
 */
final readonly class SchemaManager
{
    /**
     * Version of the audit format written in the schema_version column of new entries.
     */
    public const int SCHEMA_VERSION = 2;

    /**
     * Columns of the audit tables (schema v2).
     */
    private const array COLUMNS = [
        'id' => ['type' => 'bigIncrements'],
        'schema_version' => ['type' => 'unsignedSmallInteger', 'default' => self::SCHEMA_VERSION],
        'type' => ['type' => 'string', 'length' => 11],
        'object_id' => ['type' => 'string', 'length' => 255],
        'discriminator' => ['type' => 'string', 'length' => 255, 'nullable' => true],
        'transaction_id' => ['type' => 'char', 'length' => 26, 'nullable' => true],
        'diffs' => ['type' => 'json', 'nullable' => true],
        'extra_data' => ['type' => 'json', 'nullable' => true],
        'blame_id' => ['type' => 'string', 'length' => 255, 'nullable' => true],
        'blame' => ['type' => 'json', 'nullable' => true],
        'created_at' => ['type' => 'dateTime', 'precision' => 6],
    ];

    /**
     * Columns added to a chained audit table (integrity): the hash of the entry and the one of the entry before it.
     * Null in the entries written before the table was chained; never dropped once added: a chained table stays
     * chained (see updateAuditTable()).
     */
    private const array INTEGRITY_COLUMNS = [
        'hash' => ['type' => 'char', 'length' => 64, 'nullable' => true],
        'previous_hash' => ['type' => 'char', 'length' => 64, 'nullable' => true],
    ];

    /**
     * JSON columns stored compressed on MariaDB with the "compression" option.
     */
    private const array COMPRESSIBLE_COLUMNS = ['diffs', 'extra_data'];

    public function __construct(private EloquentProvider $provider) {}

    /**
     * Creates or updates audit schemas for all configured entities (but the ones disabled by their configuration when
     * the "skip_disabled_entities" option is on).
     */
    public function updateAuditSchema(): void
    {
        /** @var StorageService[] $storageServices */
        $storageServices = $this->provider->getStorageServices();

        foreach ($storageServices as $storageService) {
            $schema = $storageService->getConnection()->getSchemaBuilder();

            /** @var Configuration $configuration */
            $configuration = $this->provider->getConfiguration();
            $entities = $configuration->getEntities();
            // models sharing an audit table must agree on "integrity", and two storages cannot have a chained audit table
            // of the same name: refused before any change
            if ($configuration->hasIntegrity()) {
                new IntegrityManager($this->provider)->assertDistinctTableNames();
            }
            $chained = false;

            foreach (array_keys($entities) as $entity) {
                $auditTableName = $entities[$entity]['computed_audit_table_name'] ?? null;
                // an entity disabled by its configuration has no audit table with "skip_disabled_entities"
                if (null === $auditTableName || !$this->provider->hasAuditTable((string) $entity)) {
                    continue;
                }

                // the audit table of a model is created on every storage, but only chained where the model is stored
                $chainedHere = $configuration->isChainedAuditTable($auditTableName) && $this->isStoredOn((string) $entity, $storageService);
                if ($schema->hasTable($auditTableName)) {
                    $this->updateAuditTable($auditTableName, $storageService, $chainedHere);
                } else {
                    $this->createAuditTable($auditTableName, $storageService, $chainedHere);
                }

                $chained = $chained || $chainedHere;
            }

            if ($chained) {
                $this->createIntegrityTables($storageService);
            }

            // the index is only written for the entities that have an audit table
            $hasRoots = array_any(array_keys($entities), fn (int|string $entity): bool => $configuration->hasRoots((string) $entity) && $this->provider->hasAuditTable((string) $entity));
            if ($hasRoots && !$schema->hasTable($configuration->getRootIndexTableName())) {
                $this->createRootIndexTable($storageService);
            }
        }
    }

    /**
     * Creates the audit table for the given audit table name.
     *
     * @param null|bool $chained whether the table is chained on this storage (where its models are stored), from the
     *                           configuration when null
     */
    public function createAuditTable(string $auditTableName, StorageService $storageService, ?bool $chained = null): void
    {
        $schema = $storageService->getConnection()->getSchemaBuilder();

        /** @var Configuration $configuration */
        $configuration = $this->provider->getConfiguration();
        $chained ??= $configuration->isChainedAuditTable($auditTableName);
        if ($chained) {
            ChainHeads::assertSupportedConnection($storageService->getConnection());
        }

        $columns = $chained ? self::COLUMNS + self::INTEGRITY_COLUMNS : self::COLUMNS;

        $schema->create($auditTableName, function (Blueprint $table) use ($auditTableName, $columns): void {
            foreach ($columns as $column => $definition) {
                $this->addColumn($table, $column, $definition);
            }

            $suffix = md5($auditTableName);
            $table->index('type', 'type_'.$suffix.'_idx');
            $table->index('transaction_id', 'transaction_id_'.$suffix.'_idx');
            $table->index('created_at', 'created_at_'.$suffix.'_idx');
            $table->index(['object_id', 'type'], 'object_id_type_'.$suffix.'_idx');
            $table->index(['blame_id', 'created_at'], 'blame_id_created_at_'.$suffix.'_idx');
        });

        /** @var Configuration $configuration */
        $configuration = $this->provider->getConfiguration();
        if ($configuration->isCompressionEnabled()) {
            $this->syncCompression($auditTableName, $storageService->getConnection());
        }
    }

    /**
     * Adds the missing columns to an existing audit table.
     *
     * A table that has no schema_version column yet holds entries written in the legacy format. The column is added
     * with a default of 1, so that the existing entries are marked as legacy by the same statement (DDL is not
     * transactional on MySQL), then its default becomes 2 (persist() writes the version explicitly anyway). The
     * legacy table also gets created_at to the microsecond and the 11 characters of type. The legacy columns
     * (transaction_hash, blame_user, blame_user_fqdn, blame_user_firewall, ip) are kept: Entry::fromArray() reads
     * them for those entries.
     *
     * A chained table stays chained: with its "integrity" option off, its new entries would be written without hash
     * and reported as unchained, so the update is refused.
     *
     * @param null|bool $chained whether the table is chained on this storage (where its models are stored), from the
     *                           configuration when null
     *
     * @throws InvalidArgumentException when the "integrity" option of a chained table is off
     */
    public function updateAuditTable(string $auditTableName, StorageService $storageService, ?bool $chained = null): void
    {
        $connection = $storageService->getConnection();

        /** @var Configuration $configuration */
        $configuration = $this->provider->getConfiguration();
        $chained ??= $configuration->isChainedAuditTable($auditTableName);
        if ($chained) {
            ChainHeads::assertSupportedConnection($connection);
        }

        $schema = $connection->getSchemaBuilder();
        $existing = array_flip($schema->getColumnListing($auditTableName));
        if ($this->isUnchained($auditTableName, array_keys($existing))) {
            throw new InvalidArgumentException(\sprintf(
                'The audit table "%s" is chained, but its "integrity" option is off: its new entries would be written without hash, and reported as unchained. Turn the option on again, or stop chaining the table: drop its "hash" and "previous_hash" columns, its row of "%s" and its rows of "%s" (seal it and keep a copy of its checkpoints and verification records first).',
                $auditTableName,
                $configuration->getChainTableName(),
                $configuration->getVerificationTableName(),
            ));
        }

        $columns = $chained ? self::COLUMNS + self::INTEGRITY_COLUMNS : self::COLUMNS;
        $missing = array_diff_key($columns, $existing, ['id' => true]);
        if ([] === $missing) {
            $this->syncCompression($auditTableName, $connection);

            return;
        }

        $legacy = isset($missing['schema_version']);

        $schema->table($auditTableName, function (Blueprint $table) use ($missing, $legacy): void {
            foreach ($missing as $column => $definition) {
                if ($legacy && 'schema_version' === $column) {
                    // the existing entries get 1 with the column itself
                    $definition['default'] = 1;
                }

                $this->addColumn($table, $column, $definition);
            }
        });

        if ($legacy) {
            $schema->table($auditTableName, function (Blueprint $table): void {
                $this->addColumn($table, 'schema_version', self::COLUMNS['schema_version'])->change();
                $this->addColumn($table, 'type', self::COLUMNS['type'])->change();
                $this->addColumn($table, 'created_at', self::COLUMNS['created_at'])->change();
            });
        }

        if (isset($missing['transaction_id'])) {
            $schema->table($auditTableName, static function (Blueprint $table) use ($auditTableName): void {
                $table->index('transaction_id', 'transaction_id_'.md5($auditTableName).'_idx');
            });
        }

        $this->syncCompression($auditTableName, $connection);
    }

    /**
     * The columns updateAuditTable() would add to an existing audit table: writing an entry fails without them.
     *
     * @param list<string> $existing names of its columns
     *
     * @return list<string>
     *
     * @internal
     */
    public function missingColumns(array $existing, bool $chained): array
    {
        return array_values(array_diff(array_keys($chained ? self::COLUMNS + self::INTEGRITY_COLUMNS : self::COLUMNS), $existing));
    }

    /**
     * Whether an existing audit table was chained and its "integrity" option is off: updateAuditTable() refuses it.
     *
     * @param list<string> $existing names of its columns
     *
     * @internal
     */
    public function isUnchained(string $auditTableName, array $existing): bool
    {
        /** @var Configuration $configuration */
        $configuration = $this->provider->getConfiguration();

        return !$configuration->isChainedAuditTable($auditTableName) && [] !== array_intersect(array_keys(self::INTEGRITY_COLUMNS), $existing);
    }

    /**
     * Creates the table that indexes the audit entries under their roots (see #[AuditRoot]).
     *
     * root_class, root_id and audit_table are 191 characters long and object_id 255, so that the composite indexes
     * fit in the 3072 bytes InnoDB allows with utf8mb4.
     */
    public function createRootIndexTable(StorageService $storageService): void
    {
        /** @var Configuration $configuration */
        $configuration = $this->provider->getConfiguration();
        $tableName = $configuration->getRootIndexTableName();

        $storageService->getConnection()->getSchemaBuilder()->create($tableName, static function (Blueprint $table) use ($tableName): void {
            $table->bigIncrements('id');
            $table->string('root_class', 191);
            $table->string('root_id', 191);
            $table->string('root_path', 255);
            $table->string('audit_table', 191);
            $table->string('object_id', 255);
            $table->char('transaction_id', 26);
            $table->dateTime('created_at', 6);

            $suffix = md5($tableName);
            $table->index(['root_class', 'root_id', 'audit_table', 'transaction_id'], 'root_'.$suffix.'_idx');
            $table->index(['audit_table', 'object_id', 'transaction_id'], 'entry_'.$suffix.'_idx');
        });
    }

    /**
     * Creates the integrity tables of a storage when they are missing: the chain table (the hash of the last entry of
     * each chained audit table), the checkpoint table (see DH\Auditor\Integrity\Checkpoint::toRow()) and the
     * verification table (see DH\Auditor\Integrity\VerificationRecord::toRow()).
     */
    public function createIntegrityTables(StorageService $storageService): void
    {
        /** @var Configuration $configuration */
        $configuration = $this->provider->getConfiguration();
        $connection = $storageService->getConnection();
        ChainHeads::assertSupportedConnection($connection);
        $schema = $connection->getSchemaBuilder();

        if (!$schema->hasTable($configuration->getChainTableName())) {
            // in the byte order of the names on MySQL and MariaDB too, the order ChainHeads locks the heads in
            $collation = $connection instanceof MySqlConnection ? self::charset($connection).'_bin' : null;
            $schema->create($configuration->getChainTableName(), static function (Blueprint $table) use ($collation): void {
                $column = $table->string('audit_table', 191);
                if (null !== $collation) {
                    $column->collation($collation);
                }

                $column->primary();
                $table->char('hash', 64);
                // the last old entry of an adoption in progress
                $table->unsignedBigInteger('adoption')->nullable();
                $table->dateTime('updated_at');
            });
        }

        $checkpointTable = $configuration->getCheckpointTableName();
        if (!$schema->hasTable($checkpointTable)) {
            $schema->create($checkpointTable, static function (Blueprint $table) use ($checkpointTable): void {
                $table->bigIncrements('id');
                $table->string('audit_table', 191);
                $table->string('kind', 16);
                $table->unsignedBigInteger('entry_id')->nullable();
                $table->char('entry_hash', 64);
                $table->char('previous_hash', 64)->nullable();
                // kept as written: the signature covers it
                $table->text('data');
                $table->char('key_id', 16)->nullable();
                $table->string('algorithm', 32)->nullable();
                // TEXT: a post-quantum signature takes kilobytes (ML-DSA-65: 3,309 bytes)
                $table->text('signature')->nullable();
                // proofs of existence given by authorities outside the application (JSON list), added after the
                // checkpoint is stored: not covered by its signature
                $table->text('timestamps')->nullable();
                $table->dateTime('created_at');

                $table->index(['audit_table', 'id'], 'audit_table_'.md5($checkpointTable).'_idx');
            });
        }

        $verificationTable = $configuration->getVerificationTableName();
        if (!$schema->hasTable($verificationTable)) {
            $schema->create($verificationTable, static function (Blueprint $table) use ($verificationTable): void {
                $table->bigIncrements('id');
                $table->string('audit_table', 191);
                $table->dateTime('verified_at');
                $table->boolean('valid');
                // read back from the data, which the signature covers: the column only narrows the reads
                $table->boolean('from_last_seal')->default(false);
                $table->unsignedInteger('violation_count');
                $table->unsignedBigInteger('last_entry_id')->nullable();
                $table->char('last_hash', 64);
                // kept as written: the signature covers it
                $table->text('data');
                $table->char('key_id', 16)->nullable();
                $table->string('algorithm', 32)->nullable();
                // TEXT, as for the checkpoints: a post-quantum signature takes kilobytes
                $table->text('signature')->nullable();

                $table->index(['audit_table', 'verified_at', 'id'], 'audit_table_'.md5($verificationTable).'_idx');
            });
        }
    }

    /**
     * Returns the computed audit table name for a given entity.
     */
    public function getAuditTableName(string $entity): string
    {
        /** @var Configuration $configuration */
        $configuration = $this->provider->getConfiguration();

        return $configuration->getEntities()[$entity]['computed_audit_table_name']
            ?? $configuration->computeAuditTableName(
                is_subclass_of($entity, Model::class)
                    ? new $entity()->getTable()
                    : mb_strtolower(class_basename($entity)).'s'
            );
    }

    /**
     * Character set of the tables a MySQL or MariaDB connection creates.
     */
    private static function charset(MySqlConnection $connection): string
    {
        $charset = $connection->getConfig('charset');

        return \is_string($charset) && '' !== $charset ? $charset : 'utf8mb4';
    }

    private function isStoredOn(string $entity, StorageService $storageService): bool
    {
        return $this->provider->getStorageServiceForEntity($entity) === $storageService;
    }

    /**
     * Compresses (or decompresses) the compressible columns of an audit table whose compression does not match the
     * "compression" option. MariaDB only: other platforms have no column compression. Altering a column rewrites the
     * table, which (de)compresses the existing entries.
     */
    private function syncCompression(string $auditTableName, Connection $connection): void
    {
        if (!$connection instanceof MySqlConnection || !$connection->isMaria()) {
            return;
        }

        /** @var Configuration $configuration */
        $configuration = $this->provider->getConfiguration();
        $enabled = $configuration->isCompressionEnabled();

        $compressed = [];
        $rows = $connection->select(
            "SELECT COLUMN_NAME AS name FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_TYPE LIKE '%COMPRESSED%'",
            [$connection->getTablePrefix().$auditTableName],
        );
        foreach ($rows as $row) {
            $name = ((array) $row)['name'] ?? null;
            if (\is_string($name)) {
                $compressed[mb_strtolower($name)] = true;
            }
        }

        $grammar = $connection->getQueryGrammar();
        $modifications = [];
        foreach (self::COMPRESSIBLE_COLUMNS as $column) {
            if ($enabled !== isset($compressed[$column])) {
                // the COMPRESSED attribute directly follows the type; MariaDB adds the JSON_VALID() check itself
                $modifications[] = 'MODIFY '.$grammar->wrap($column).' JSON'.($enabled ? ' COMPRESSED' : '').' NULL DEFAULT NULL';
            }
        }

        if ([] !== $modifications) {
            $connection->statement('ALTER TABLE '.$grammar->wrapTable($auditTableName).' '.implode(', ', $modifications));
        }
    }

    /**
     * @param array{type: string, length?: int, nullable?: bool, default?: int, precision?: int} $definition
     */
    private function addColumn(Blueprint $table, string $column, array $definition): ColumnDefinition
    {
        $col = match ($definition['type']) {
            'bigIncrements' => $table->bigIncrements($column),
            'unsignedSmallInteger' => $table->unsignedSmallInteger($column),
            'json' => $table->json($column),
            'dateTime' => $table->dateTime($column, $definition['precision'] ?? 0),
            'char' => $table->char($column, $definition['length'] ?? 255),
            default => $table->string($column, $definition['length'] ?? 255),
        };

        if ($definition['nullable'] ?? false) {
            $col->nullable();
        }

        if (\array_key_exists('default', $definition)) {
            $col->default($definition['default']);
        }

        return $col;
    }
}
