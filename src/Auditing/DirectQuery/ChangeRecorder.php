<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Eloquent\Auditing\DirectQuery;

use DH\Auditor\Provider\Eloquent\Auditing\Event\EloquentSubscriber;
use DH\Auditor\Provider\Eloquent\Configuration;
use DH\Auditor\Provider\Eloquent\EloquentProvider;
use DH\Auditor\Provider\Eloquent\Model\RootReference;
use Illuminate\Database\Eloquent\Model;

/**
 * Runs a direct UPDATE or DELETE statement and records what it changed: its rows are read first, with its own condition
 * (and locked, `SELECT … FOR UPDATE`, where the platform has it), and those of an UPDATE are read again by key
 * afterwards. Each row changed is described by a new model filled with it, as if this model had been saved or deleted.
 *
 * @internal
 */
final readonly class ChangeRecorder
{
    /** Keys per statement when rows are read by key. */
    private const int CHUNK_SIZE = 500;

    public function __construct(private EloquentProvider $provider, private EloquentSubscriber $subscriber) {}

    /**
     * @param \Closure(): bool         $execute  runs the statement
     * @param \Closure(): ?int         $rowCount the number of rows it changed, once run; null when it is not known
     * @param array<int|string, mixed> $values   values bound to the statement, by position (from 1) or name
     * @param \Closure(string): void   $refuse   called with the reason when the changes cannot all be audited; throws
     *                                           unless the statement may run without audit
     *
     * @return array{bool, null|string, int} the result of the statement, why its changes are not all recorded (null
     *                                       when they are), and the number of rows whose changes are
     */
    public function record(DirectWrite $write, \Closure $execute, \Closure $rowCount, array $values, \Closure $refuse): array
    {
        $maxRows = $this->configuration()->getDirectQueriesMaxRows();
        $records = $this->select($write, $values, $maxRows + 1);
        $before = $this->byKey($write, $records);
        if (\count($records) > $maxRows || null === $before) {
            $reason = null === $before
                ? $this->unidentified($write)
                : \sprintf('it changes more than %d rows ("direct_queries_max_rows" option)', $maxRows);
            $refuse($reason);

            return [$execute(), $reason, 0];
        }

        $isDelete = SqlStatement::DELETE === $write->statement->kind;
        // the roots of a removed row are found while the rows its relations point to still exist
        $removals = $isDelete ? $this->removals($write, $before) : [];

        if (!$execute()) {
            return [false, null, 0];
        }

        $rows = $rowCount();
        // DELETE IGNORE, a trigger or a rule may have kept rows
        $after = $isDelete && $rows === \count($before) ? [] : $this->byKey($write, $this->selectByKey($write, $before));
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
        $models = array_map(static fn (array $change): int => spl_object_id($change[0]), [...$updates, ...$removals]);

        return [true, $reason, \count(array_unique($models))];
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
     * The state of $rows now, those deleted meanwhile left out.
     *
     * @param array<array-key, array<string, mixed>> $rows
     *
     * @return list<array<string, mixed>>
     */
    private function selectByKey(DirectWrite $write, array $rows): array
    {
        $keyName = $write->models[0]->getKeyName();
        $key = $write->connection->getQueryGrammar()->wrap($keyName);
        $selected = [];
        // the keys of the array are not the values read: "1" is 1 there
        foreach (array_chunk(array_column($rows, $keyName), self::CHUNK_SIZE) as $chunk) {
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
