<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Eloquent\Persistence\Revert;

use DH\Auditor\Integrity\EntryHasher;
use DH\Auditor\Model\Entry;
use DH\Auditor\Model\TransactionType;
use DH\Auditor\Provider\Eloquent\Auditing\Transaction\AuditTrait;
use DH\Auditor\Provider\Eloquent\Configuration;
use DH\Auditor\Provider\Eloquent\EloquentProvider;
use DH\Auditor\Provider\Eloquent\Persistence\Reader\Filter\SimpleFilter;
use DH\Auditor\Provider\Eloquent\Persistence\Reader\Query;
use DH\Auditor\Provider\Eloquent\Persistence\Reader\Reader;
use DH\Auditor\Revert\Field;
use DH\Auditor\Revert\FieldKind;
use DH\Auditor\Revert\ObjectState;
use DH\Auditor\Revert\Obstacle;
use DH\Auditor\Revert\ObstacleKind;
use DH\Auditor\Revert\Reference;
use DH\Auditor\Revert\RevertOperation;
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
 * @phpstan-type Column array{type: string, scale: ?int, nullable: bool, hasDefault: bool, isGenerated: bool}
 */
final class RevertStore implements RevertStoreInterface
{
    use AuditTrait;

    private const array DATE_TYPES = ['date', 'datetime', 'timestamp', 'timestamptz', 'smalldatetime', 'datetime2', 'datetimeoffset'];

    /** Dates stored as an instant: the same one is written with any offset. */
    private const array ZONED_TYPES = ['timestamptz', 'datetimeoffset'];

    private const array INTEGER_TYPES = ['tinyint', 'smallint', 'mediumint', 'int', 'integer', 'bigint', 'int2', 'int4', 'int8'];

    private const array NUMERIC_TYPES = ['numeric', 'decimal', 'number', 'money', 'smallmoney', 'float', 'float4', 'float8', 'double', 'real', ...self::INTEGER_TYPES];

    /** Rows read at once, below the parameters that every database takes. */
    private const int CHUNK_SIZE = 500;

    /** @var array<string, null|Model> */
    private array $models = [];

    /** @var array<string, null|Model> an empty model by class */
    private array $prototypes = [];

    /** @var array<string, array<string, Column>> */
    private array $columns = [];

    /** @var array<string, array<string, array{string, string}>> [table, column] by table and column */
    private array $foreignKeys = [];

    private ?\DateTimeZone $sessionTimeZone = null;

    /** @var array<string, list<Entry>> entries read by history(), by class */
    private array $history = [];

    /** @var array<string, array<string, list<string>>> JSON documents of the snapshots of the removals, by object and column */
    private array $documents = [];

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

        $deletedAt = $this->deletedAtColumn($model);
        $foreignKeys = $this->foreignKeys($model->getTable());
        $values = [];
        $unreadable = [];
        foreach ($model->getAttributes() as $name => $value) {
            $name = (string) $name;
            if ($name !== $deletedAt && $this->isIgnored($model, $name)) {
                // the "ignored_columns_resolver" decides for each model
                $unreadable[$name] = true;
            }

            // a foreign key that is not audited still tells which row goes first
            $values[$name] = isset($foreignKeys[$name]) && \is_scalar($value)
                ? $this->reference($object->class, $name, (string) $value)
                : $this->readValue($object->class, $name, $value);
        }

        return new ObjectState($values, null !== $deletedAt && null !== ($values[$deletedAt] ?? null), $unreadable);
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

        $config = $this->entityConfig($class);
        $isUnreadable = $field !== $this->deletedAtColumn($model)
            && !self::isAuditedColumn($field, $config['ignored_columns'], $config['audited_columns']);

        return new Field(match (true) {
            isset($configuration->getMasks($class)[$field]) => FieldKind::Masked,
            $column['isGenerated'], $model->usesTimestamps() && $field === $model->getUpdatedAtColumn() => FieldKind::Automatic,
            // not audited any more: its former entries are not read
            $isUnreadable => FieldKind::Unreadable,
            // the entry of a labelled document may hold its label or not
            self::isJsonCast($model, $field), \in_array($column['type'], ['json', 'jsonb'], true) => isset($config['diff_label_resolvers'][$field]) ? FieldKind::Unreadable : FieldKind::Json,
            isset($this->foreignKeys($model->getTable())[$field]) => FieldKind::Association,
            default => FieldKind::Value,
        }, $column['nullable'], \in_array($column['type'], self::NUMERIC_TYPES, true), $column['scale'], $column['hasDefault']);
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

        if ('sqlite' === $this->connection->getDriverName()) {
            // it keeps the text of a time or a date: another one would not be found by the queries of the application
            return $value;
        }

        // "9:30", as a form gives it, comes back as "09:30:00"
        if ('time' === $type && 1 === preg_match('/^(-?)(\d{1,3}):(\d{2})(?::(\d{2})(\.\d+)?)?$/D', $value, $time)) {
            return \sprintf('%s%02d:%s:%s', $time[1], $time[2], $time[3], $time[4] ?? '00').mb_rtrim($time[5] ?? '', '.0');
        }

        $date = $this->date($class, $field, $value);
        if (!$date instanceof \DateTimeImmutable) {
            return $value;
        }

        // the driver writes the microseconds and the offset its own way
        if (\in_array($type, self::ZONED_TYPES, true)) {
            return self::withoutZeros($date->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s.u')).'+00:00';
        }

        return 'date' === $type
            ? $date->format('Y-m-d')
            : self::withoutZeros($date->format('Y-m-d H:i:s.u'));
    }

    public function instant(string $class, string $field, mixed $value): ?\DateTimeInterface
    {
        return \is_string($value) ? $this->date($class, $field, $value) : null;
    }

    public function countLinks(Reference $object, string $field, Reference $target): ?int
    {
        $prototype = $this->prototype($object->class);
        if (!$prototype instanceof Model || !$this->relation($prototype, $field) instanceof BelongsToMany) {
            return null;
        }

        $model = $this->find($object);

        return $model instanceof Model ? $this->relation($model, $field)?->newPivotStatementForId($target->id)->count() : 0;
    }

    public function isAudited(string $class): bool
    {
        return $this->provider->isAudited($class);
    }

    public function history(Reference $object): array
    {
        $entries = self::query($this->provider, $object->class)
            ->addFilter(new SimpleFilter(Query::OBJECT_ID, $object->id))
            ->execute()
        ;
        $this->history[$object->class] = [...$this->history[$object->class] ?? [], ...$entries];

        return $entries;
    }

    /**
     * Keeps the text of the JSON documents that the snapshots of the removals of an object hold.
     *
     * @param list<Entry> $entries
     */
    public function keepDocuments(Reference $object, array $entries): void
    {
        foreach ($entries as $entry) {
            foreach (TransactionType::Remove->value === $entry->type ? $entry->getDiffs() : [] as $name => $change) {
                $document = \is_array($change) ? $change['old'] ?? null : null;
                if (\is_string($document) && \is_array(self::decodeJson($document))) {
                    $this->documents[(string) $object][(string) $name][] = $document;
                }
            }
        }
    }

    /**
     * The entries that no longer give their hash, in the chained audit tables, among the ones given and those that
     * history() read: what they hold would be written in the data of the application.
     *
     * @param array<string, list<Entry>> $entries by a class of the audit table they were read from: the one that an
     *                                            altered entry names proves nothing
     *
     * @return list<Obstacle>
     */
    public function altered(array $entries): array
    {
        $configuration = $this->provider->getConfiguration();
        \assert($configuration instanceof Configuration);
        $tables = [];
        $objects = [];
        foreach ([$entries, $this->history] as $read) {
            foreach ($read as $class => $classEntries) {
                $query = self::query($this->provider, $class);
                if (!$configuration->isChainedAuditTable($query->getTable())) {
                    continue;
                }

                $table = spl_object_id($query->getConnection()).'.'.$query->getTable();
                $tables[$table] ??= $query;
                foreach ($classEntries as $entry) {
                    $objects[$table][(int) $entry->id] ??= new Reference($class, $entry->objectId);
                }
            }
        }

        $obstacles = [];
        foreach ($tables as $table => $query) {
            foreach (array_chunk(array_keys($objects[$table] ?? []), self::CHUNK_SIZE) as $ids) {
                $rows = $query->getConnection()->table($query->getTable())->whereIn('id', $ids)->orderBy('id')->get()->all();
                $chainStart = null;
                foreach ($rows as $row) {
                    $row = array_change_key_case((array) $row);
                    $id = is_numeric($row['id'] ?? null) ? (int) $row['id'] : 0;
                    if (null === $row['hash']) {
                        $chainStart ??= self::chainStart($query);
                    }

                    // written after a chained entry, one without hash lost it
                    if (EntryHasher::isAltered($row) || null === $row['hash'] && $id > $chainStart) {
                        $object = $objects[$table][$id];
                        $obstacles[] = new Obstacle(ObstacleKind::Altered, $object, \sprintf('%s: its audit entry %d ("%s") was modified, or redacted, since it was written.', $object, $id, $query->getTable()));
                    }
                }
            }
        }

        return $obstacles;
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

    public function softDeleteField(string $class): ?string
    {
        $model = $this->prototype($class);

        return $model instanceof Model ? $this->deletedAtColumn($model) : null;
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

        return $this->columns[$table] ??= array_column(\array_map(static fn (array $column): array => [
            'name' => $column['name'],
            'type' => mb_strtolower($column['type_name']),
            // "decimal(10,2)"; a type without its precision keeps every decimal
            'scale' => 1 === preg_match('/^(?:decimal|numeric)\(\d+(?:,\s*(\d+))?\)/i', $column['type'], $matches) ? (int) ($matches[1] ?? 0) : null,
            'nullable' => $column['nullable'],
            'isGenerated' => null !== ($column['generation'] ?? null),
            // MariaDB writes the absence of a default value "NULL", as SQLite and PostgreSQL ("NULL::…") do an explicit one
            'hasDefault' => (null !== $column['default'] && 1 !== preg_match('/^null(::.+)?$/Di', $column['default'])) || $column['auto_increment'] || null !== ($column['generation'] ?? null),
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
    public function rawValue(Reference $object, Model $model, string $column, mixed $value): mixed
    {
        if ($value instanceof Reference) {
            $value = $value->id;

            return str_contains($this->columns($model::class)[$column]['type'] ?? '', 'int') ? (int) $value : $value;
        }

        if (!\is_array($value)) {
            return $value;
        }

        $value = [] === $value && 'object' === ($model->getCasts()[$column] ?? null) ? new \stdClass() : self::withEmptyObjects($value, $this->document($object, $model, $column, $value));

        return json_encode($value, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
    }

    /**
     * The columns of an operation cast to an object where nothing tells an empty object from an empty list: the entries
     * write both the same way.
     *
     * @return list<string>
     */
    public function uncertainDocuments(RevertOperation $operation): array
    {
        $model = $this->find($operation->object) ?? $this->prototype($operation->object->class);
        $names = [];
        foreach ($operation->values as $name => $value) {
            if ($model instanceof Model && \is_array($value) && [] !== $value && 'object' === ($model->getCasts()[$name] ?? null) && self::isUncertain($value, $this->document($operation->object, $model, $name, $value))) {
                $names[] = $name;
            }
        }

        return $names;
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
     * Id of the first chained entry of an audit table.
     */
    private static function chainStart(Query $query): int
    {
        $id = $query->getConnection()->table($query->getTable())->whereNotNull('hash')->min('id');

        return is_numeric($id) ? (int) $id : PHP_INT_MAX;
    }

    /**
     * A JSON document read as arrays, where the empty objects of the current one are objects again: an array does not
     * tell {} from [].
     */
    private static function withEmptyObjects(mixed $value, mixed $current): mixed
    {
        if (!\is_array($value)) {
            return $value;
        }

        if ([] === $value) {
            return $current instanceof \stdClass && [] === (array) $current ? new \stdClass() : [];
        }

        $current = \is_object($current) || \is_array($current) ? (array) $current : [];
        foreach ($value as $key => $item) {
            $value[$key] = self::withEmptyObjects($item, $current[$key] ?? null);
        }

        return $value;
    }

    /**
     * Whether a document holds an empty list or object that the other one does not tell.
     */
    private static function isUncertain(mixed $value, mixed $current): bool
    {
        if ([] === $value) {
            return !\is_array($current) && !$current instanceof \stdClass;
        }

        $current = \is_object($current) || \is_array($current) ? (array) $current : [];

        return \is_array($value) && array_any($value, static fn (mixed $item, int|string $key): bool => self::isUncertain($item, $current[$key] ?? null));
    }

    /**
     * What tells the empty objects of a document that the entries hold as arrays: the snapshot of a removal, which holds
     * its text, or else the current document.
     *
     * @param array<array-key, mixed> $value
     */
    private function document(Reference $object, Model $model, string $column, array $value): mixed
    {
        foreach ($this->documents[(string) $object][$column] ?? [] as $json) {
            if (self::decodeJson($json) === $value) {
                return json_decode($json);
            }
        }

        $current = $model->getAttributes()[$column] ?? null;

        return \is_string($current) ? json_decode($current) : null;
    }

    private static function withoutZeros(string $date): string
    {
        return (string) preg_replace('/\.?0+$/D', '', $date, 1);
    }

    /**
     * The time zone in which the database reads a date written without offset.
     */
    private function sessionTimeZone(): \DateTimeZone
    {
        if (!$this->sessionTimeZone instanceof \DateTimeZone) {
            $name = 'pgsql' === $this->connection->getDriverName() ? $this->connection->scalar('SHOW timezone') : null;

            try {
                $this->sessionTimeZone = new \DateTimeZone(\is_string($name) ? $name : 'UTC');
            } catch (\Exception) {
                $this->sessionTimeZone = new \DateTimeZone('UTC');
            }
        }

        return $this->sessionTimeZone;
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

        return \array_map(\strval(...), array_keys($configuration->getEntities()));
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
        $type = $this->columns($class)[$field]['type'] ?? null;
        if (!\in_array($type, self::DATE_TYPES, true)) {
            return null;
        }

        try {
            return new \DateTimeImmutable($value, \in_array($type, self::ZONED_TYPES, true) ? $this->sessionTimeZone() : null);
        } catch (\Exception) {
            return null;
        }
    }
}
