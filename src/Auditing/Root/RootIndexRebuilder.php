<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Eloquent\Auditing\Root;

use DH\Auditor\Attribute\AuditRoot;
use DH\Auditor\Exception\InvalidArgumentException;
use DH\Auditor\Provider\Eloquent\Configuration;
use DH\Auditor\Provider\Eloquent\EloquentProvider;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Eloquent\Relations\Relation;

/**
 * Rebuilds the audit root index of existing audit entries, by replaying their diffs: the foreign key of the first
 * relation of a path is read from the diffs of the model itself, the next relations from the audit history of the
 * models the path goes through, as they were when the entry was written.
 *
 * - Only belongsTo and morphTo relations can be replayed: their foreign key (and morph type) is a column of the model,
 *   recorded in its diffs. A path that goes through a hasOne, morphOne or hasOneThrough relation is not indexed.
 * - The models a path goes through must be audited, with their foreign keys neither ignored nor masked.
 * - Only schema v2 entries are indexed. Only missing rows are written and no row is ever deleted: rows written by
 *   hand or by a "root_resolver" (which cannot be replayed) are kept, and a rebuild can be run again safely.
 *
 * Use it after adding a root path to a model whose entries already exist, or after upgrading legacy audit tables.
 */
final class RootIndexRebuilder
{
    /**
     * Rows inserted per statement.
     */
    private const int CHUNK_SIZE = 500;

    /**
     * Values of the relations of audited models over time: class => relation => object id => list of [position, value].
     *
     * @var array<string, array<string, array<string, list<array{string, ?array{string, string}}>>>>
     */
    private array $timelines = [];

    /**
     * Keys of the related models whose relation designates them by another column than their key.
     *
     * @var array<string, ?string> class, owner key and value => key
     */
    private array $ownerKeys = [];

    /**
     * Entries of the tables a path goes through whose diffs cannot be decoded.
     */
    private int $unreadableInTimelines = 0;

    public function __construct(private readonly EloquentProvider $provider) {}

    /**
     * Adds the missing index rows of the audit tables of $entities (all the audited models by default), and returns,
     * by audit table, the number of entries read, of index rows written (to write, with $dryRun), of entries skipped
     * because they are in schema v1 or have no transaction id, and of entries whose diffs cannot be decoded.
     *
     * Models without root paths (#[AuditRoot] or the "roots" option) or without audit table are left out: the result
     * is empty when no model has root paths.
     *
     * @param null|list<string> $entities FQCNs of audited models, all by default
     *
     * @return array<string, array{entries: int, rows: int, legacy: int, unreadable: int}> keyed by audit table
     *
     * @throws InvalidArgumentException when a model of $entities is not audited
     */
    public function rebuild(?array $entities = null, bool $dryRun = false): array
    {
        $configuration = $this->configuration();
        $audited = array_map(strval(...), array_keys($configuration->getEntities()));
        $unknown = array_diff($entities ?? [], $audited);
        if ([] !== $unknown) {
            throw new InvalidArgumentException(\sprintf('Unknown audited entities: %s.', implode(', ', $unknown)));
        }

        $results = [];
        foreach ($this->tables($entities) as $auditTable => $table) {
            $results[$auditTable] = $this->rebuildTable($auditTable, $table['connection'], $table['entities'], $dryRun);
        }

        return $results;
    }

    /**
     * Audit tables whose entries have root paths, with the paths of each model written to them.
     *
     * @param null|list<string> $entities
     *
     * @return array<string, array{connection: Connection, entities: array<string, list<string>>}> keyed by audit table
     */
    private function tables(?array $entities): array
    {
        $configuration = $this->configuration();
        $tables = [];
        foreach ($configuration->getEntities() as $entity => $options) {
            $entity = (string) $entity;
            $paths = $configuration->getRoots($entity);
            if ([] === $paths || !$this->provider->hasAuditTable($entity)) {
                continue;
            }

            if (null !== $entities && !\in_array($entity, $entities, true)) {
                continue;
            }

            $table = \is_array($options) ? $options['computed_audit_table_name'] ?? null : null;
            \assert(\is_string($table));
            $tables[$table] ??= [
                'connection' => $this->provider->getStorageServiceForEntity($entity)->getConnection(),
                'entities' => [],
            ];
            $tables[$table]['entities'][$entity] = $paths;
        }

        return $tables;
    }

    /**
     * @param array<string, list<string>> $entities root paths by model written to the audit table
     *
     * @return array{entries: int, rows: int, legacy: int, unreadable: int}
     */
    private function rebuildTable(string $auditTable, Connection $connection, array $entities, bool $dryRun): array
    {
        $indexTable = $this->configuration()->getRootIndexTableName();
        $single = 1 === \count($entities) ? array_key_first($entities) : null;
        $allPaths = array_values(array_unique(array_merge(...array_values($entities))));

        $rows = [];
        $entries = 0;
        $legacy = 0;
        $unreadable = 0;
        $unreadableBefore = $this->unreadableInTimelines;

        /** @var array<string, array<string, mixed>> $state object id => column => value */
        $state = [];
        $result = $connection->table($auditTable)
            ->select(['id', 'object_id', 'transaction_id', 'diffs', 'created_at', 'schema_version'])
            ->orderBy('created_at')
            ->orderBy('transaction_id')
            ->orderBy('id')
            ->cursor()
        ;

        foreach ($result as $row) {
            $row = (array) $row;
            ++$entries;
            if (2 > $this->schemaVersion($row) || !\is_string($row['transaction_id'] ?? null) || '' === $row['transaction_id']) {
                ++$legacy;

                continue;
            }

            $diffs = $this->diffs($row['diffs'] ?? null);
            if (null === $diffs) {
                ++$unreadable;

                continue;
            }

            // several models may share an audit table: the class of an entry is read from the source of its diffs
            $source = \is_array($diffs['source'] ?? null) ? $diffs['source'] : [];
            $entity = \is_string($source['class'] ?? null) ? $source['class'] : $single;
            if (null === $entity || !isset($entities[$entity])) {
                continue;
            }

            $changes = \is_array($diffs['changes'] ?? null) ? $diffs['changes'] : [];
            $objectId = \is_scalar($row['object_id'] ?? null) ? (string) $row['object_id'] : '';
            $createdAt = \is_scalar($row['created_at'] ?? null) ? (string) $row['created_at'] : '';
            $position = $createdAt.' '.$row['transaction_id'];

            $before = $state[$objectId] ?? [];
            $after = $this->apply($before, $changes, $entity);
            $state[$objectId] = $after;

            $found = [];
            foreach ($entities[$entity] as $path) {
                $segments = $this->segments($path);
                $first = array_shift($segments);
                $relation = $this->belongsTo($entity, $first);
                if (!$relation instanceof BelongsTo) {
                    continue;
                }

                // values of the first relation: before and after the entry when it changes its foreign key
                $values = [$this->reference($relation, $after)];
                if ($this->changes($relation, $changes)) {
                    $values[] = $this->reference($relation, $before);
                }

                foreach ($values as $value) {
                    foreach ($segments as $segment) {
                        $value = null === $value ? null : $this->valueAt($value[0], $value[1], $segment, $position);
                    }

                    if (null !== $value) {
                        $found[$value[0]."\0".$value[1]."\0".$path] = [$value[0], $value[1], $path];
                    }
                }
            }

            foreach ($found as [$rootClass, $rootId, $path]) {
                $rows[] = [
                    'root_class' => $rootClass,
                    'root_id' => $rootId,
                    'root_path' => $path,
                    'audit_table' => $auditTable,
                    'object_id' => $objectId,
                    'transaction_id' => $row['transaction_id'],
                    'created_at' => $createdAt,
                ];
            }
        }

        // rows already in the index are kept, and never written twice
        $existing = [];
        if ([] !== $allPaths) {
            $existingRows = $connection->table($indexTable)
                ->select(['root_class', 'root_id', 'root_path', 'object_id', 'transaction_id'])
                ->where('audit_table', $auditTable)
                ->whereIn('root_path', $allPaths)
                ->cursor()
            ;
            foreach ($existingRows as $existingRow) {
                $existing[implode("\0", array_map(static fn (mixed $value): string => \is_scalar($value) ? (string) $value : '', (array) $existingRow))] = true;
            }
        }

        $rows = array_values(array_filter($rows, static function (array $row) use (&$existing): bool {
            $key = implode("\0", [$row['root_class'], $row['root_id'], $row['root_path'], $row['object_id'], $row['transaction_id']]);
            if (isset($existing[$key])) {
                return false;
            }

            $existing[$key] = true;

            return true;
        }));

        if (!$dryRun && [] !== $rows) {
            $connection->transaction(static function () use ($connection, $indexTable, $rows): void {
                foreach (array_chunk($rows, self::CHUNK_SIZE) as $chunk) {
                    $connection->table($indexTable)->insert($chunk);
                }
            });
        }

        // unreadable diffs of the tables a path goes through count with the first table that reads them
        $unreadable += $this->unreadableInTimelines - $unreadableBefore;

        return ['entries' => $entries, 'rows' => \count($rows), 'legacy' => $legacy, 'unreadable' => $unreadable];
    }

    /**
     * Value of a relation of a model at a position of the history, from its audit table.
     *
     * @return null|array{string, string} class and key of the related model
     */
    private function valueAt(string $class, string $id, string $segment, string $position): ?array
    {
        $value = null;
        foreach ($this->timeline($class, $segment)[$id] ?? [] as [$at, $candidate]) {
            if (strcmp($at, $position) > 0) {
                break;
            }

            $value = $candidate;
        }

        return $value;
    }

    /**
     * @return array<string, list<array{string, ?array{string, string}}>>
     */
    private function timeline(string $class, string $segment): array
    {
        if (isset($this->timelines[$class][$segment])) {
            return $this->timelines[$class][$segment];
        }

        $timeline = [];
        $options = $this->configuration()->getEntities()[$class] ?? null;
        $auditTable = \is_array($options) ? $options['computed_audit_table_name'] ?? null : null;
        $relation = $this->belongsTo($class, $segment);
        if (\is_string($auditTable) && $relation instanceof BelongsTo && $this->provider->hasAuditTable($class)) {
            $result = $this->provider->getStorageServiceForEntity($class)->getConnection()->table($auditTable)
                ->select(['object_id', 'transaction_id', 'diffs', 'created_at', 'schema_version'])
                ->whereIn('type', ['insert', 'update'])
                ->orderBy('created_at')
                ->orderBy('transaction_id')
                ->orderBy('id')
                ->cursor()
            ;

            /** @var array<string, array<string, mixed>> $state */
            $state = [];
            foreach ($result as $row) {
                $row = (array) $row;
                if (2 > $this->schemaVersion($row)) {
                    continue;
                }

                $diffs = $this->diffs($row['diffs'] ?? null);
                if (null === $diffs) {
                    ++$this->unreadableInTimelines;

                    continue;
                }

                $changes = \is_array($diffs['changes'] ?? null) ? $diffs['changes'] : [];
                if (!$this->changes($relation, $changes)) {
                    continue;
                }

                $objectId = \is_scalar($row['object_id'] ?? null) ? (string) $row['object_id'] : '';
                $state[$objectId] = $this->apply($state[$objectId] ?? [], $changes, $class);
                $at = (\is_scalar($row['created_at'] ?? null) ? (string) $row['created_at'] : '').' '.(\is_scalar($row['transaction_id'] ?? null) ? (string) $row['transaction_id'] : '');
                $timeline[$objectId][] = [$at, $this->reference($relation, $state[$objectId])];
            }
        }

        return $this->timelines[$class][$segment] = $timeline;
    }

    /**
     * The values of the columns of a model after an entry: the "new" values of its changes, except masked columns.
     *
     * @param array<string, mixed>    $state
     * @param array<array-key, mixed> $changes
     *
     * @return array<string, mixed>
     */
    private function apply(array $state, array $changes, string $entity): array
    {
        $masks = $this->configuration()->getMasks($entity);
        foreach ($changes as $column => $change) {
            if (!\is_string($column) || !\is_array($change) || !\array_key_exists('new', $change) || isset($masks[$column])) {
                continue;
            }

            $value = $change['new'];
            // a value with a #[DiffLabel] is recorded as {value, label}
            if (\is_array($value) && \array_key_exists('value', $value) && \array_key_exists('label', $value)) {
                $value = $value['value'];
            }

            $state[$column] = $value;
        }

        return $state;
    }

    /**
     * Whether the changes of an entry hold the foreign key (or the morph type) of a relation.
     *
     * @param array<array-key, mixed> $changes
     */
    private function changes(BelongsTo $relation, array $changes): bool
    {
        return array_any($this->columns($relation), static fn (string $column): bool => \is_array($changes[$column] ?? null) && \array_key_exists('new', $changes[$column]));
    }

    /**
     * @return list<string> foreign key and, for a morphTo relation, morph type
     */
    private function columns(BelongsTo $relation): array
    {
        $columns = [$relation->getForeignKeyName()];
        if ($relation instanceof MorphTo) {
            $columns[] = $relation->getMorphType();
        }

        return $columns;
    }

    /**
     * The model a relation designates from the column values of its parent.
     *
     * @param array<string, mixed> $state
     *
     * @return null|array{string, string} class and key of the related model
     */
    private function reference(BelongsTo $relation, array $state): ?array
    {
        $foreignKey = $state[$relation->getForeignKeyName()] ?? null;
        if (!\is_scalar($foreignKey) || '' === (string) $foreignKey) {
            return null;
        }

        if ($relation instanceof MorphTo) {
            $type = $state[$relation->getMorphType()] ?? null;
            if (!\is_string($type) || '' === $type) {
                return null;
            }

            $class = Relation::getMorphedModel($type) ?? $type;
            if (!class_exists($class) || !is_subclass_of($class, Model::class)) {
                return null;
            }

            $related = new $class();
        } else {
            $related = $relation->getRelated();
        }

        $ownerKey = $relation->getOwnerKeyName() ?? $related->getKeyName();
        if ($ownerKey === $related->getKeyName()) {
            return [$related::class, (string) $foreignKey];
        }

        // the relation designates the related model by another column: its key is read from its current row
        $cacheKey = $related::class."\0".$ownerKey."\0".$foreignKey;
        if (!\array_key_exists($cacheKey, $this->ownerKeys)) {
            $key = $related->newQueryWithoutScopes()->where($ownerKey, $foreignKey)->value($related->getKeyName());
            $this->ownerKeys[$cacheKey] = \is_scalar($key) && '' !== (string) $key ? (string) $key : null;
        }

        $key = $this->ownerKeys[$cacheKey];

        return null === $key ? null : [$related::class, $key];
    }

    /**
     * The relation $segment of $class when it can be replayed (belongsTo or morphTo), null otherwise.
     */
    private function belongsTo(string $class, string $segment): ?BelongsTo
    {
        if (!class_exists($class) || !is_subclass_of($class, Model::class) || !method_exists($class, $segment)) {
            return null;
        }

        $relation = new $class()->{$segment}();

        return $relation instanceof BelongsTo ? $relation : null;
    }

    /**
     * @return non-empty-list<string>
     */
    private function segments(string $path): array
    {
        return new AuditRoot($path)->getSegments();
    }

    /**
     * @param array<string, mixed> $row
     */
    private function schemaVersion(array $row): int
    {
        return is_numeric($row['schema_version'] ?? null) ? (int) $row['schema_version'] : 1;
    }

    /**
     * @return null|array<array-key, mixed> the decoded diffs, null when they cannot be decoded
     */
    private function diffs(mixed $diffs): ?array
    {
        if (!\is_string($diffs)) {
            return null;
        }

        try {
            $decoded = json_decode($diffs, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }

        return \is_array($decoded) ? $decoded : null;
    }

    private function configuration(): Configuration
    {
        $configuration = $this->provider->getConfiguration();
        \assert($configuration instanceof Configuration);

        return $configuration;
    }
}
