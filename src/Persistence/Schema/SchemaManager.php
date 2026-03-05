<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Eloquent\Persistence\Schema;

use DH\Auditor\Provider\Eloquent\Configuration;
use DH\Auditor\Provider\Eloquent\EloquentProvider;
use DH\Auditor\Provider\Eloquent\Service\StorageService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;

final readonly class SchemaManager
{
    /** Audit table columns definition */
    private const array COLUMNS = [
        'id' => ['type' => 'bigIncrements'],
        'type' => ['type' => 'string', 'length' => 10, 'nullable' => false],
        'object_id' => ['type' => 'string', 'length' => 255, 'nullable' => false],
        'discriminator' => ['type' => 'string', 'length' => 255, 'nullable' => true],
        'transaction_hash' => ['type' => 'string', 'length' => 40, 'nullable' => true],
        'diffs' => ['type' => 'json', 'nullable' => true],
        'extra_data' => ['type' => 'json', 'nullable' => true],
        'blame_id' => ['type' => 'string', 'length' => 255, 'nullable' => true],
        'blame_user' => ['type' => 'string', 'length' => 255, 'nullable' => true],
        'blame_user_fqdn' => ['type' => 'string', 'length' => 255, 'nullable' => true],
        'blame_user_firewall' => ['type' => 'string', 'length' => 100, 'nullable' => true],
        'ip' => ['type' => 'string', 'length' => 45, 'nullable' => true],
        'created_at' => ['type' => 'dateTime', 'nullable' => false],
    ];

    public function __construct(private EloquentProvider $provider) {}

    /**
     * Creates or updates audit schemas for all configured entities.
     */
    public function updateAuditSchema(): void
    {
        /** @var StorageService[] $storageServices */
        $storageServices = $this->provider->getStorageServices();

        foreach ($storageServices as $storageService) {
            $schema = $storageService->getConnection()->getSchemaBuilder();
            $entities = $this->provider->getConfiguration()->getEntities();

            foreach (array_keys($entities) as $entity) {
                $auditTableName = $entities[$entity]['computed_audit_table_name'] ?? null;
                if (null === $auditTableName) {
                    continue;
                }

                if ($schema->hasTable($auditTableName)) {
                    $this->updateAuditTable($auditTableName, $storageService);
                } else {
                    $this->createAuditTable($auditTableName, $storageService);
                }
            }
        }
    }

    /**
     * Creates the audit table for the given audit table name.
     */
    public function createAuditTable(string $auditTableName, StorageService $storageService): void
    {
        $schema = $storageService->getConnection()->getSchemaBuilder();

        $schema->create($auditTableName, static function (Blueprint $table) use ($auditTableName): void {
            $table->bigIncrements('id');
            $table->string('type', 10);
            $table->string('object_id', 255);
            $table->string('discriminator', 255)->nullable();
            $table->string('transaction_hash', 40)->nullable();
            $table->json('diffs')->nullable();
            $table->json('extra_data')->nullable();
            $table->string('blame_id', 255)->nullable();
            $table->string('blame_user', 255)->nullable();
            $table->string('blame_user_fqdn', 255)->nullable();
            $table->string('blame_user_firewall', 100)->nullable();
            $table->string('ip', 45)->nullable();
            $table->dateTime('created_at');

            $suffix = md5($auditTableName);
            $table->index('type', 'type_'.$suffix.'_idx');
            $table->index('object_id', 'object_id_'.$suffix.'_idx');
            $table->index('discriminator', 'discriminator_'.$suffix.'_idx');
            $table->index('transaction_hash', 'transaction_hash_'.$suffix.'_idx');
            $table->index('blame_id', 'blame_id_'.$suffix.'_idx');
            $table->index('created_at', 'created_at_'.$suffix.'_idx');
        });
    }

    /**
     * Ensures an existing audit table has all required columns (adds missing ones).
     */
    public function updateAuditTable(string $auditTableName, StorageService $storageService): void
    {
        $schema = $storageService->getConnection()->getSchemaBuilder();

        $schema->table($auditTableName, function (Blueprint $table) use ($auditTableName, $schema): void {
            foreach (self::COLUMNS as $column => $definition) {
                if ('id' === $column) {
                    continue; // never alter the primary key
                }

                if (!$schema->hasColumn($auditTableName, $column)) {
                    $this->addColumn($table, $column, $definition);
                }
            }
        });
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
     * @param array<string, mixed> $definition
     */
    private function addColumn(Blueprint $table, string $column, array $definition): void
    {
        $col = match ($definition['type']) {
            'bigIncrements' => $table->bigIncrements($column),
            'json' => $table->json($column),
            'dateTime' => $table->dateTime($column),
            default => $table->string($column, $definition['length'] ?? 255),
        };

        if ($definition['nullable'] ?? false) {
            $col->nullable();
        }
    }
}
