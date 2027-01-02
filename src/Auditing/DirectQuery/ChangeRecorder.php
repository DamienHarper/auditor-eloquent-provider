<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Eloquent\Auditing\DirectQuery;

use DH\Auditor\Provider\Eloquent\Auditing\Event\EloquentSubscriber;
use DH\Auditor\Provider\Eloquent\Configuration;
use DH\Auditor\Provider\Eloquent\EloquentProvider;
use DH\Auditor\Provider\Eloquent\Model\RootReference;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\MySqlConnection;

/**
 * Runs a direct UPDATE, DELETE or INSERT statement and records what it changed: its rows are read first, with its own condition
 * (and locked, `SELECT … FOR UPDATE`, where the platform has it), and those of an UPDATE are read again by key
 * afterwards. The rows of an INSERT are those it returns (`RETURNING *`), or are read by key where the database has no
 * such clause (MySQL). Each row changed is described by a new model filled with it, as if this model had been saved or
 * deleted.
 *
 * @internal
 */
final readonly class ChangeRecorder
{
    /** Keys per statement when rows are read by key. */
    private const int CHUNK_SIZE = 500;

    public function __construct(private EloquentProvider $provider, private EloquentSubscriber $subscriber) {}

    /**
     * Whether the database has a RETURNING clause for INSERT statements.
     */
    public static function hasInsertReturning(Connection $connection): bool
    {
        $version = $connection->getPdo()->getAttribute(\PDO::ATTR_SERVER_VERSION);
        $version = \is_string($version) ? $version : '';

        return match ($connection->getDriverName()) {
            'pgsql' => true,
            'sqlite' => version_compare($version, '3.35', '>='),
            // MariaDB may prefix its version: "5.5.5-10.11.6-MariaDB"
            default => 1 === preg_match('~(\d+\.\d+)\.\d+-MariaDB~i', $version, $matches) && version_compare($matches[1], '10.5', '>='),
        };
    }

    /**
     * @param \Closure(string): void $refuse called with the reason when the changes cannot all be audited; throws
     *                                       unless the statement may run without audit
     *
     * @return array{bool, null|string, int} the result of the statement, why its changes are not all recorded (null
     *                                       when they are), and the number of rows whose changes are
     */
    public function record(DirectWrite $write, WatchedStatement $statement, \Closure $refuse): array
    {
        if (SqlStatement::INSERT === $write->statement->kind) {
            return $this->recordInsert($write, $statement, $refuse);
        }

        $maxRows = $this->configuration()->getDirectQueriesMaxRows();
        $records = $this->select($write, $statement->getValues(), $maxRows + 1);
        $before = $this->byKey($write, $records);
        if (\count($records) > $maxRows || null === $before) {
            $reason = null === $before
                ? $this->unidentified($write)
                : \sprintf('it changes more than %d rows ("direct_queries_max_rows" option)', $maxRows);
            $refuse($reason);

            return [$statement->runAsWritten(), $reason, 0];
        }

        $isDelete = SqlStatement::DELETE === $write->statement->kind;
        // the roots of a removed row are found while the rows its relations point to still exist
        $removals = $isDelete ? $this->removals($write, $before) : [];

        if (!$statement->runAsWritten()) {
            return [false, null, 0];
        }

        $rows = $statement->changedRows();
        // DELETE IGNORE, a trigger or a rule may have kept rows
        $after = $isDelete && $rows === \count($before) ? [] : $this->byKey($write, $this->selectByKey($write, array_column($before, $write->models[0]->getKeyName())));
        if (null === $after) {
            // rows that did not match the condition have the same key
            $reason = $this->unidentified($write);
            $refuse($reason);

            return [true, $reason, 0];
        }

        $changes = $isDelete ? [[], array_values(array_diff_key($removals, $after))] : $this->updates($write, $before, $after);

        $reason = null;
        if (null !== $rows && $rows > \count($before)) {
            // the rows read are locked: the others started to match in between
            $reason = \sprintf('it changed %d rows, but only %d matched its condition when they were read: another transaction inserted or changed the others meanwhile', $rows, \count($before));
            $refuse($reason);
        }

        [$updates, $removals] = $changes;
        if ([] !== $updates || [] !== $removals) {
            $this->subscriber->addDirectChanges($write->connection, $updates, $removals);
        }

        // a soft delete can be both an update and a removal of its row
        $models = \array_map(static fn (array $change): int => spl_object_id($change[0]), [...$updates, ...$removals]);

        return [true, $reason, \count(array_unique($models))];
    }

    /**
     * @param \Closure(string): void $refuse
     *
     * @return array{bool, null|string, int}
     */
    private function recordInsert(DirectWrite $write, WatchedStatement $statement, \Closure $refuse): array
    {
        $maxRows = $this->configuration()->getDirectQueriesMaxRows();
        $returning = self::hasInsertReturning($write->connection) ? InsertReturning::of($write->statement) : null;
        if ($returning instanceof InsertReturning) {
            $result = $statement->runInstead($returning->sql);
            if (!$result instanceof \PDOStatement) {
                return [false, null, 0];
            }

            [$rows, $returned, $last] = $returning->read($result, $maxRows, 'pgsql' === $write->connection->getDriverName());
            $statement->giveBack($returned);
            $count = $returned->count;
            if ($write->connection instanceof MySqlConnection && !$write->statement->returning) {
                $statement->setLastInsertId($this->lastInsertId($write, $rows[0] ?? [], $last));
            }
        } else {
            $reason = $this->unreadable($write, $statement);
            if (null !== $reason) {
                $refuse($reason);
            }

            if (!$statement->runAsWritten()) {
                return [false, null, 0];
            }

            if (null !== $reason) {
                return [true, $reason, 0];
            }

            $count = $statement->rowCount();
            $rows = $count > $maxRows ? [] : $this->insertedRows($write, $statement, $count);
        }

        $reason = match (true) {
            $count > $maxRows => \sprintf('it inserted more than %d rows ("direct_queries_max_rows" option)', $maxRows),
            \count($rows) !== $count => \sprintf('only %d of the %d rows it inserted could be read by their key', \count($rows), $count),
            null === $this->byKey($write, $rows) => $this->unidentified($write),
            default => null,
        };
        if (null !== $reason) {
            $refuse($reason);

            return [true, $reason, 0];
        }

        $insertions = [];
        foreach ($rows as $row) {
            $model = $this->model($write, $row);
            $model->wasRecentlyCreated = true;
            if ($this->provider->isAudited($model)) {
                $insertions[] = $model;
            }
        }

        if ([] !== $insertions) {
            $this->subscriber->addDirectChanges($write->connection, [], [], $insertions);
        }

        return [true, null, \count($insertions)];
    }

    /**
     * Why the rows of an INSERT could not be read by their keys (MySQL), as the server is set or by the values bound to
     * it; null when they can.
     */
    private function unreadable(DirectWrite $write, WatchedStatement $statement): ?string
    {
        $keys = $this->keysSet($write, $statement);
        $set = array_filter($keys, $this->isKeySet(...));
        if ($write->models[0]->getIncrementing() && [] !== $set && \count($set) < \count($keys)) {
            return 'it sets the key of some of its rows only, and MySQL has no RETURNING clause';
        }

        // the number of rows of an INSERT … VALUES is known when it starts: InnoDB reserves their keys at once. Those of
        // an INSERT … SELECT are reserved as it goes, unless it locks the table.
        if (null !== $write->statement->insertedRows || 2 !== $this->variable($write, '@@innodb_autoinc_lock_mode')) {
            return null;
        }

        return 'the keys an INSERT … SELECT generates may not follow each other (MySQL, "innodb_autoinc_lock_mode" = 2)';
    }

    /**
     * The rows an INSERT has just inserted, read by their keys (MySQL): those it set, or those generated from the last
     * insert id, which is the one of its first row.
     *
     * @return list<array<string, mixed>>
     */
    private function insertedRows(DirectWrite $write, WatchedStatement $statement, int $count): array
    {
        if (0 === $count) {
            return [];
        }

        $keys = $this->keysSet($write, $statement);
        $first = (int) $statement->getLastInsertId();
        // 0 is a key like any other in the SQL mode NO_AUTO_VALUE_ON_ZERO: no key is generated
        if ([] === array_filter($keys, $this->isKeySet(...)) && 0 !== $first) {
            $step = 1 === $count ? 1 : $this->variable($write, '@@auto_increment_increment');
            $keys = \array_map(static fn (int $i): int => $first + $i * $step, range(0, $count - 1));
        }

        return $this->selectByKey($write, $keys);
    }

    /**
     * The keys an INSERT … VALUES sets, empty when it does not name the key.
     *
     * @return list<mixed>
     */
    private function keysSet(DirectWrite $write, WatchedStatement $statement): array
    {
        $keys = [];
        $values = $statement->getValues();
        foreach (SqlStatement::insertedValues($write->sql, mb_strtolower($write->models[0]->getKeyName()), true) ?? [] as $value) {
            $keys[] = \is_array($value) ? $value[0] : $values[$value] ?? $values[':'.$value] ?? null;
        }

        return $keys;
    }

    /**
     * Whether a key given to an auto-incremented column is not generated: NULL and 0 are (MySQL).
     */
    private function isKeySet(mixed $key): bool
    {
        return null !== $key && (!is_numeric($key) || 0 !== (int) $key);
    }

    /**
     * What PDO::lastInsertId() would give after an INSERT whose rows are read with a RETURNING clause, which MariaDB
     * then does not tell: the first key generated, or the last key set.
     *
     * @param array<string, mixed> $first
     * @param array<string, mixed> $last
     */
    private function lastInsertId(DirectWrite $write, array $first, array $last): string
    {
        $key = $write->models[0]->getKeyName();
        if (!$write->models[0]->getIncrementing() || !is_numeric($first[$key] ?? null) || !is_numeric($last[$key] ?? null)) {
            return '0';
        }

        $columns = $write->statement->insertedColumns;
        if (null !== $columns && !\in_array(mb_strtolower($key), $columns, true)) {
            return (string) $first[$key];
        }

        // LAST_INSERT_ID() keeps the one of a former statement when no key is generated
        $generated = $this->variable($write, 'LAST_INSERT_ID()');

        return (string) ($generated === (int) $first[$key] ? $generated : $last[$key]);
    }

    private function variable(DirectWrite $write, string $name): int
    {
        $rows = $write->connection->selectFromWriteConnection('SELECT '.$name.' AS value');
        $row = (array) ($rows[0] ?? []);

        return is_numeric($row['value'] ?? null) ? (int) $row['value'] : 0;
    }

    /**
     * @param array<array-key, array<string, mixed>> $rows
     *
     * @return array<array-key, array{Model, null|array<string, mixed>, null|string, null|list<RootReference>}>
     */
    private function removals(DirectWrite $write, array $rows): array
    {
        $removals = [];
        foreach ($rows as $key => $row) {
            $model = $this->model($write, $row);
            if ($this->provider->isAudited($model)) {
                $removals[$key] = [$model, $this->snapshot($row), null, $this->subscriber->resolveRoots($model)];
            }
        }

        return $removals;
    }

    /**
     * The updates and the removals (soft deletes) between two states of the rows.
     *
     * @param array<array-key, array<string, mixed>> $before
     * @param array<array-key, array<string, mixed>> $after
     *
     * @return array{list<array{Model, array{dirty: array<string, mixed>, originals: array<string, mixed>}}>, list<array{Model, null|array<string, mixed>, null|string, null|list<RootReference>}>}
     */
    private function updates(DirectWrite $write, array $before, array $after): array
    {
        $updates = [];
        $removals = [];
        foreach ($before as $key => $row) {
            // a row deleted meanwhile (by a trigger) has no new state to tell
            if (!isset($after[$key])) {
                continue;
            }

            $model = $this->model($write, $row);
            if (!$this->provider->isAudited($model)) {
                continue;
            }

            // the model tells the changes: two values equivalent for its casts are none
            $model->setRawAttributes($after[$key]);
            $dirty = $model->getDirty();
            $originals = [];
            foreach (array_keys($dirty) as $column) {
                $originals[$column] = $model->getRawOriginal($column);
            }

            $model->syncOriginal();

            $deletedAt = method_exists($model, 'getDeletedAtColumn') ? $model->getDeletedAtColumn() : null;
            if (\is_string($deletedAt) && isset($dirty[$deletedAt]) && null === $originals[$deletedAt]) {
                $removals[] = [$model, $this->snapshot($row), EloquentSubscriber::SOFT_DELETE, $this->subscriber->resolveRoots($model)];
                unset($dirty[$deletedAt], $dirty[(string) $model->getUpdatedAtColumn()]);
            }

            if ($model->usesTimestamps() && 1 < \count($dirty)) {
                // set by Laravel along with the other columns
                unset($dirty[(string) $model->getUpdatedAtColumn()]);
            }

            if ([] !== $dirty) {
                $updates[] = [$model, ['dirty' => $dirty, 'originals' => array_intersect_key($originals, $dirty)]];
            }
        }

        return [$updates, $removals];
    }

    /**
     * Rows the statement is about to change: $limit at most, unless it has its own LIMIT.
     *
     * @param array<int|string, mixed> $values
     *
     * @return list<array<string, mixed>>
     */
    private function select(DirectWrite $write, array $values, int $limit): array
    {
        $statement = $write->statement;
        $sql = 'SELECT * FROM '.$statement->tableSql.(null === $statement->alias ? '' : ' AS '.$statement->alias);
        if (null !== $statement->where) {
            $sql .= ' WHERE '.$statement->where;
        }

        // its own ORDER BY and LIMIT (MySQL, MariaDB, SQLite) select the same rows
        $sql .= ' '.$statement->tail;
        if (null === $statement->tail || 1 !== preg_match('~\bLIMIT\b~i', $statement->tail)) {
            $sql .= ' LIMIT '.$limit;
        }

        $bindings = [];
        foreach ($statement->whereParameters as $parameter) {
            if (\is_int($parameter)) {
                $bindings[] = $values[$parameter] ?? null;
            } else {
                $bindings[$parameter] = $values[$parameter] ?? $values[':'.$parameter] ?? null;
            }
        }

        return $this->fetch($write, $sql, $bindings);
    }

    /**
     * The state of the rows now, those deleted meanwhile left out.
     *
     * @param list<mixed> $keys as read: "1" is not 1 for every platform
     *
     * @return list<array<string, mixed>>
     */
    private function selectByKey(DirectWrite $write, array $keys): array
    {
        $key = $write->connection->getQueryGrammar()->wrap($write->models[0]->getKeyName());
        $selected = [];
        foreach (array_chunk($keys, self::CHUNK_SIZE) as $chunk) {
            $selected[] = $this->fetch(
                $write,
                'SELECT * FROM '.$write->statement->tableSql.' WHERE '.$key.' IN ('.implode(', ', array_fill(0, \count($chunk), '?')).')',
                $chunk,
            );
        }

        return array_merge(...$selected);
    }

    /**
     * Reads rows and locks them until the end of the transaction, where the platform can (SQLite locks the whole
     * database for writing). A read without lock could give an older state of the rows, the one of the snapshot of the
     * transaction (MySQL and MariaDB, REPEATABLE READ).
     *
     * @param array<int|string, mixed> $bindings
     *
     * @return list<array<string, mixed>>
     */
    private function fetch(DirectWrite $write, string $sql, array $bindings): array
    {
        if ('sqlite' !== $write->connection->getDriverName()) {
            $sql .= ' FOR UPDATE';
        }

        $rows = [];
        foreach ($write->connection->selectFromWriteConnection($sql, $bindings) as $record) {
            $row = [];
            foreach ((array) $record as $column => $value) {
                // pdo_pgsql gives the binary columns as streams, which can be read once
                $row[(string) $column] = \is_resource($value) ? stream_get_contents($value) : $value;
            }

            $rows[] = $row;
        }

        return $rows;
    }

    /**
     * The rows by key, null when the key of the model does not identify them.
     *
     * @param list<array<string, mixed>> $rows
     *
     * @return null|array<array-key, array<string, mixed>>
     */
    private function byKey(DirectWrite $write, array $rows): ?array
    {
        $keyName = $write->models[0]->getKeyName();
        $byKey = [];
        foreach ($rows as $row) {
            $key = $row[$keyName] ?? null;
            if ((!\is_int($key) && !\is_string($key)) || isset($byKey[$key])) {
                return null;
            }

            $byKey[$key] = $row;
        }

        return $byKey;
    }

    private function unidentified(DirectWrite $write): string
    {
        return \sprintf('the key of the model ("%s") does not identify its rows', $write->models[0]->getKeyName());
    }

    /**
     * A model filled with a row, as a query would return it, without its "retrieved" event.
     *
     * @param array<string, mixed> $row
     */
    private function model(DirectWrite $write, array $row): Model
    {
        $prototype = $write->models[0];

        return $prototype::withoutEvents(static fn (): Model => $prototype->newFromBuilder($row, $write->connection->getName()));
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return null|array<string, mixed>
     */
    private function snapshot(array $row): ?array
    {
        return $this->configuration()->isFullSnapshotOnRemoveEnabled() ? $row : null;
    }

    private function configuration(): Configuration
    {
        $configuration = $this->provider->getConfiguration();
        \assert($configuration instanceof Configuration);

        return $configuration;
    }
}
