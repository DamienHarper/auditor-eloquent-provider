<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Eloquent\Persistence\Revert;

use DH\Auditor\Provider\Eloquent\Auditing\Transaction\AuditTrait;
use DH\Auditor\Provider\Eloquent\Configuration;
use DH\Auditor\Provider\Eloquent\EloquentProvider;
use DH\Auditor\Provider\Eloquent\Persistence\Reader\Filter\SimpleFilter;
use DH\Auditor\Provider\Eloquent\Persistence\Reader\Query;
use DH\Auditor\Provider\Eloquent\Persistence\Reader\Reader;
use DH\Auditor\Revert\Field;
use DH\Auditor\Revert\FieldKind;
use DH\Auditor\Revert\ObjectState;
use DH\Auditor\Revert\Reference;
use DH\Auditor\Revert\RevertStoreInterface;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * The models of one connection, as the audit entries write them: by column, with their raw values. The columns of the
 * foreign keys of the database are associations.
 *
 * @internal
 *
 * @phpstan-type Column array{type: string, nullable: bool, hasDefault: bool}
 */
final class RevertStore implements RevertStoreInterface
{
    use AuditTrait;

    private const array DATE_TYPES = ['date', 'datetime', 'timestamp', 'timestamptz', 'smalldatetime', 'datetime2', 'datetimeoffset'];

    /** @var array<string, null|Model> */
    private array $models = [];

    /** @var array<string, null|Model> an empty model by class */
    private array $prototypes = [];

    /** @var array<string, array<string, Column>> */
    private array $columns = [];

    /** @var array<string, array<string, array{string, string}>> [table, column] by table and column */
    private array $foreignKeys = [];

    /**
     * @param array<string, true> $objects the objects of the entries ("Class#id"), as keys
     * @param bool                $lock    whether to lock the rows read, in the transaction of the revert
     */
    public function __construct(
        private readonly EloquentProvider $provider,
        private readonly Connection $connection,
        private readonly array $objects = [],
        private readonly bool $lock = false,
    ) {}

    public function load(Reference $object): ?ObjectState
    {
        if (!$this->prototype($object->class) instanceof Model) {
            return $this->rowExists($object) ? new ObjectState([]) : null;
        }

        $model = $this->find($object);
        if (!$model instanceof Model) {
            return null;
        }

        $values = [];
        foreach ($model->getAttributes() as $name => $value) {
            $name = (string) $name;
            $values[$name] = $this->readValue($object->class, $name, $value);
        }

        $deletedAt = $this->deletedAtColumn($model);

        return new ObjectState($values, null !== $deletedAt && null !== ($values[$deletedAt] ?? null));
    }

    public function field(string $class, string $field): ?Field
    {
        $model = $this->prototype($class);
        $column = $this->columns($class)[$field] ?? null;
        if (!$model instanceof Model || null === $column) {
            return null;
        }

        $configuration = $this->provider->getConfiguration();
        \assert($configuration instanceof Configuration);

        return new Field(match (true) {
            isset($configuration->getMasks($class)[$field]) => FieldKind::Masked,
            $model->usesTimestamps() && $field === $model->getUpdatedAtColumn() => FieldKind::Automatic,
            self::isJsonCast($model, $field), \in_array($column['type'], ['json', 'jsonb'], true) => FieldKind::Json,
            isset($this->foreignKeys($model->getTable())[$field]) => FieldKind::Association,
            default => FieldKind::Value,
        }, $column['nullable']);
    }

    public function readValue(string $class, string $field, mixed $value): mixed
    {
        if (!\is_scalar($value)) {
            return $value;
        }

        $kind = $this->field($class, $field)?->kind;
        if (FieldKind::Association === $kind) {
            return $this->reference($class, $field, (string) $value);
        }

        if (!\is_string($value)) {
            return $value;
        }

        if (FieldKind::Json === $kind) {
            $decoded = self::decodeJson($value);

            return false === $decoded ? $value : $decoded;
        }

        $type = $this->columns($class)[$field]['type'] ?? null;
        if ('bpchar' === $type) {
            return mb_rtrim($value, ' ');
        }

        $date = $this->date($class, $field, $value);
        if (!$date instanceof \DateTimeImmutable) {
            return $value;
        }

        // the driver writes the microseconds and the offset its own way
        return 'date' === $type && 'sqlite' !== $this->connection->getDriverName()
            ? $date->format('Y-m-d')
            : (string) preg_replace('/\.?0+$/D', '', $date->format('Y-m-d H:i:s.u'), 1);
    }

    public function instant(string $class, string $field, mixed $value): ?\DateTimeInterface
    {
        return \is_string($value) ? $this->date($class, $field, $value) : null;
    }

    public function isLinked(Reference $object, string $field, Reference $target): ?bool
    {
        $prototype = $this->prototype($object->class);
        if (!$prototype instanceof Model || !$this->relation($prototype, $field) instanceof BelongsToMany) {
            return null;
        }

        $model = $this->find($object);

        return $model instanceof Model && true === $this->relation($model, $field)?->newPivotStatementForId($target->id)->exists();
    }

    public function isAudited(string $class): bool
    {
        return $this->provider->hasAuditTable($class);
    }

    public function history(Reference $object): array
    {
        return self::query($this->provider, $object->class)
            ->addFilter(new SimpleFilter(Query::OBJECT_ID, $object->id))
            ->execute()
        ;
    }

    /**
     * The entries of the audit table of a model, oldest first, whatever the roles and the read scope: what a revert
     * leaves out must be told.
     */
    public static function query(EloquentProvider $provider, string $class): Query
    {
        return new Query(
            new Reader($provider)->getEntityAuditTableName($class),
            $provider->getStorageServiceForEntity($class)->getConnection(),
            $provider->getAuditor()->getConfiguration()->timezone,
        )->setEntity($class)->addOrderBy(Query::ID, 'ASC');
    }

    /**
     * The model, soft deleted ones included; the same instance each time.
     */
    public function find(Reference $object): ?Model
    {
        $key = (string) $object;
        if (!\array_key_exists($key, $this->models)) {
            $query = $this->prototype($object->class)?->newQueryWithoutScopes()->whereKey($object->id);
            if ($this->lock) {
                $query?->lockForUpdate();
            }

            $this->models[$key] = $query?->first();
        }

        return $this->models[$key];
    }

    /**
     * Gives the model of an object created again.
     */
    public function set(Reference $object, Model $model): void
    {
        $this->models[(string) $object] = $model;
    }

    /**
     * An empty model; null when the class is not a model (any more).
     */
    public function prototype(string $class): ?Model
    {
        if (!\array_key_exists($class, $this->prototypes)) {
            $this->prototypes[$class] = is_subclass_of($class, Model::class) && !new \ReflectionClass($class)->isAbstract() ? new $class() : null;
        }

        return $this->prototypes[$class];
    }

    public function deletedAtColumn(Model $model): ?string
    {
        $column = method_exists($model, 'getDeletedAtColumn') ? $model->getDeletedAtColumn() : null;

        return \is_string($column) ? $column : null;
    }

    /**
     * The columns of the table of a model, by name.
     *
     * @return array<string, Column>
     */
    public function columns(string $class): array
    {
        $table = $this->prototype($class)?->getTable();
        if (null === $table) {
            return [];
        }

        return $this->columns[$table] ??= array_column(array_map(static fn (array $column): array => [
            'name' => $column['name'],
            'type' => mb_strtolower($column['type_name']),
            'nullable' => $column['nullable'],
            'hasDefault' => null !== $column['default'] || $column['auto_increment'] || null !== ($column['generation'] ?? null),
        ], $this->connection->getSchemaBuilder()->getColumns($table)), null, 'name');
    }

    /**
     * The foreign keys of a table made of one column: the table (without the prefix of the connection) and the column
     * they refer to, by column.
     *
     * @return array<string, array{string, string}>
     */
    public function foreignKeys(string $table): array
    {
        if (!isset($this->foreignKeys[$table])) {
            $this->foreignKeys[$table] = [];
            foreach ($this->connection->getSchemaBuilder()->getForeignKeys($table) as $foreignKey) {
                if (1 === \count($foreignKey['columns'])) {
                    $this->foreignKeys[$table][$foreignKey['columns'][0]] = [$this->withoutPrefix($foreignKey['foreign_table']), $foreignKey['foreign_columns'][0]];
                }
            }
        }

        return $this->foreignKeys[$table];
    }

    public function withoutPrefix(string $table): string
    {
        $prefix = $this->connection->getTablePrefix();

        return '' !== $prefix && str_starts_with($table, $prefix) ? mb_substr($table, mb_strlen($prefix)) : $table;
    }

    /**
     * Whether the audit entries of a model leave a column out: ignored, or not in "audited_columns".
     */
    public function isIgnored(Model $model, string $column): bool
    {
        [$ignored, $audited] = $this->columnFilter($model, $this->entityConfig($model::class));

        return !self::isAuditedColumn($column, $ignored, $audited);
    }

    /**
     * A value of the plan, as the database takes it.
     */
    public function rawValue(Model $model, string $column, mixed $value): mixed
    {
        if ($value instanceof Reference) {
            $value = $value->id;

            return str_contains($this->columns($model::class)[$column]['type'] ?? '', 'int') ? (int) $value : $value;
        }

        if (!\is_array($value)) {
            return $value;
        }

        $cast = $model->getCasts()[$column] ?? null;

        // an empty document may be an object
        return [] === $value && 'object' === $cast ? '{}' : json_encode($value, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
    }

    /**
     * The many-to-many relation of a model, null when it has none of this name. The name comes from an audit entry:
     * no method of Eloquent is called ("delete"…), nor one that needs arguments.
     *
     * @return null|BelongsToMany<Model, Model>
     */
    public function relation(Model $model, string $name): ?BelongsToMany
    {
        if (!method_exists($model, $name)) {
            return null;
        }

        $method = new \ReflectionMethod($model, $name);
        $type = $method->getReturnType();
        if (!$method->isPublic() || $method->isStatic() || $method->getNumberOfRequiredParameters() > 0
            || str_starts_with((string) $method->getFileName(), \dirname((string) new \ReflectionClass(Model::class)->getFileName()).\DIRECTORY_SEPARATOR)
            || $type instanceof \ReflectionNamedType && !is_a($type->getName(), BelongsToMany::class, true)
        ) {
            return null;
        }

        $relation = $model->{$name}();

        // a pivot that points to another column than the key of the related model does not tell which one it is
        return $relation instanceof BelongsToMany && $relation->getRelatedKeyName() === $relation->getRelated()->getKeyName() ? $relation : null;
    }

    /**
     * The object that a foreign key points to: a model when its table has one, the one of the entries first; a row
     * ("table.column#value") otherwise.
     */
    private function reference(string $class, string $field, string $value): Reference
    {
        $model = $this->prototype($class);
        \assert($model instanceof Model);
        [$table, $column] = $this->foreignKeys($model->getTable())[$field];

        $reference = null;
        foreach ($this->classes() as $candidate) {
            $target = $this->prototype($candidate);
            if ($target instanceof Model && $target->getTable() === $table && $target->getKeyName() === $column && $target->getConnection() === $this->connection) {
                if (isset($this->objects[$candidate.'#'.$value])) {
                    return new Reference($candidate, $value);
                }

                $reference ??= new Reference($candidate, $value);
            }
        }

        return $reference ?? new Reference($table.'.'.$column, $value);
    }

    /**
     * @return list<string>
     */
    private function classes(): array
    {
        $configuration = $this->provider->getConfiguration();
        \assert($configuration instanceof Configuration);

        return array_map(strval(...), array_keys($configuration->getEntities()));
    }

    /**
     * Whether the row "table.column#value" exists.
     */
    private function rowExists(Reference $row): bool
    {
        $position = mb_strrpos($row->class, '.');

        return false !== $position
            && $this->connection->table(mb_substr($row->class, 0, $position))->where(mb_substr($row->class, $position + 1), $row->id)->exists();
    }

    private function date(string $class, string $field, string $value): ?\DateTimeImmutable
    {
        if (!\in_array($this->columns($class)[$field]['type'] ?? null, self::DATE_TYPES, true)) {
            return null;
        }

        try {
            return new \DateTimeImmutable($value);
        } catch (\Exception) {
            return null;
        }
    }
}
