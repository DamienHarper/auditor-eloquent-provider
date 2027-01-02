<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Eloquent\Auditing\DirectQuery;

use DH\Auditor\Provider\Eloquent\Configuration;
use DH\Auditor\Provider\Eloquent\EloquentProvider;
use DH\Auditor\Provider\Eloquent\Tests\Auditing\DirectQuery\DirectQueryAuditorTest;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Pivot;
use Illuminate\Database\Events\ConnectionEstablished;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\Query\Processors\Processor;

/**
 * Watches the INSERT, UPDATE, DELETE and TRUNCATE statements run on the tables of the audited models without the model events
 * the auditor hears ("direct queries": query builder, relations, raw SQL, models saved quietly).
 *
 * With `direct_queries: 'warn'` (option of the provider, or of the model), each of them that changed rows is reported
 * by a warning on the logger of the provider. With `'audit'`, the ChangeRecorder reads its rows before and after it, and
 * each row changed gives an entry marked `"direct": true`, written when the database transaction is committed. A statement
 * run outside of a transaction runs in one, so that it is not committed without its entries. Once a statement has run, a
 * DirectQueryEvent tells what became of it.
 *
 * Laravel calls beforeExecuting() before each statement of a connection. When it is a direct query, the class of the
 * next statement PDO prepares is replaced with WatchedStatement, for that statement only: it calls run() in place of
 * the execution.
 *
 * @internal
 *
 * @see DirectQueryAuditorTest
 */
final class DirectQueryAuditor
{
    /** Statements kept once read. */
    private const int CACHE_SIZE = 100;

    /** Length of the longest statement kept once read, in bytes. */
    private const int CACHED_LENGTH = 5_000;

    /** Frames of the call stack between the statement and the model that runs it, at most. */
    private const int MAX_FRAMES = 25;

    /** Methods of a model that run a statement between two events. */
    private const array SAVE_METHODS = ['performInsert', 'insertAndSetId', 'performInsertOrIgnore', 'performUpdate', 'performDeleteOnModel', 'runSoftDelete'];

    /** Those that only fire events on a model that exists, and change every row of the query otherwise. */
    private const array INCREMENT_METHODS = ['incrementOrDecrement', 'incrementOrDecrementEach'];

    /** Methods of a connection that prepare their statement on its read server, if it has one. */
    private const array SELECT_METHODS = ['select', 'selectResultSets', 'cursor'];

    /**
     * Auditor of each connection watched: a callback of a connection cannot be removed, a provider built again for the
     * same connection (tests, workers) replaces the previous one.
     *
     * @var null|\WeakMap<Connection, \WeakReference<self>>
     */
    private static ?\WeakMap $auditors = null;

    /**
     * Audited models by table and connection: those of the connection first, then those of the others.
     *
     * @var \WeakMap<Connection, array{string, array<string, list<Model>>, array<string, list<Model>>}>
     */
    private \WeakMap $tables;

    /**
     * Statements read, by SQL and platform kind (the same statements come back: loops, workers).
     *
     * @var array<string, ?SqlStatement>
     */
    private array $statements = [];

    /**
     * Direct query about to be run by each connection, until it is.
     *
     * @var \WeakMap<Connection, DirectWrite>
     */
    private \WeakMap $expected;

    /**
     * What to tell of the direct query each connection just ran (see tell()).
     *
     * @var \WeakMap<Connection, \Closure(): void>
     */
    private \WeakMap $outcomes;

    /**
     * PDOs whose statement class is replaced, with their former class, by connection.
     *
     * @var \WeakMap<Connection, list<array{\PDO, array<mixed>}>>
     */
    private \WeakMap $statementClasses;

    public function __construct(private readonly EloquentProvider $provider)
    {
        $this->tables = new \WeakMap();
        $this->expected = new \WeakMap();
        $this->outcomes = new \WeakMap();
        $this->statementClasses = new \WeakMap();
    }

    /**
     * Watches the statements of $connections, of the connections Laravel has already made and of those it will make.
     *
     * @param list<Connection> $connections
     */
    public function register(Dispatcher $dispatcher, array $connections): void
    {
        $resolver = Model::getConnectionResolver();
        if ($resolver instanceof DatabaseManager) {
            $connections = [...$connections, ...array_values($resolver->getConnections())];
        }

        foreach ($connections as $connection) {
            $this->watch($connection);
        }

        $dispatcher->listen(ConnectionEstablished::class, function (ConnectionEstablished $event): void {
            $this->watch($event->connection);
            $expected = $this->expected[$event->connection] ?? null;
            if ($expected instanceof DirectWrite) {
                // Laravel opened a new connection to run the statement again
                $this->waitFor($expected);
            }
        });
        $dispatcher->listen(QueryExecuted::class, $this->onQueryExecuted(...));
    }

    /**
     * Watches the statements of a connection, in place of the auditor of another provider that did.
     */
    public function watch(Connection $connection): void
    {
        self::$auditors ??= new \WeakMap();
        $isWatched = isset(self::$auditors[$connection]);
        self::$auditors[$connection] = \WeakReference::create($this);
        if (!$isWatched) {
            $connection->beforeExecuting(static function (string $sql, array $bindings, Connection $connection): void {
                (self::$auditors[$connection] ?? null)?->get()?->beforeExecuting($sql, $connection);
            });
        }
    }

    /**
     * Forgets the statements waited for (a job or a request that ended on an exception).
     */
    public function reset(): void
    {
        foreach ($this->statementClasses as $connection => $ignored) {
            $this->stopWaiting($connection);
        }

        $this->expected = new \WeakMap();
        $this->outcomes = new \WeakMap();
        $this->tables = new \WeakMap();
    }

    /**
     * Gives the PDO of the connection its statement class back.
     */
    public function stopWaiting(Connection $connection): void
    {
        $statementClasses = $this->statementClasses[$connection] ?? [];
        unset($this->statementClasses[$connection]);
        foreach ($statementClasses as [$pdo, $statementClass]) {
            $pdo->setAttribute(\PDO::ATTR_STATEMENT_CLASS, $statementClass);
        }
    }

    /**
     * The direct query of a statement PDO prepared while $expected was waited for: $expected, or what a callback of the
     * application added something to (a comment…) since. Null when it is another statement: PDO still waits for $expected
     * after it failed to prepare it.
     */
    public function writeOf(DirectWrite $expected, string $sql): ?DirectWrite
    {
        if ($sql === $expected->sql) {
            return $expected;
        }

        if (!str_contains($sql, $expected->sql)) {
            return null;
        }

        $statement = $this->parse($sql, $this->isMySQL($expected->connection));
        if (!$statement instanceof SqlStatement) {
            return null;
        }

        return $this->write($statement, $sql, $expected->connection, $expected->table, $expected->models, $expected->isSelect ? ['select'] : []);
    }

    /**
     * Runs a direct query in place of its statement.
     */
    public function run(DirectWrite $write, WatchedStatement $statement): bool
    {
        if ($write->isAudit && null === $write->unsupported) {
            return $this->audit($write, $statement);
        }

        if ($write->isAudit) {
            $this->refuse($write, $write->unsupported ?? '');
        }

        $result = $statement->runAsWritten();
        // still expected when it throws: Laravel may run it again on a new connection
        unset($this->expected[$write->connection]);
        if ($result) {
            // the rows changed by a statement that was not read (TRUNCATE, several tables, a CTE…) are not known
            $rows = null === $write->statement->unsupported ? $statement->changedRows() : null;
            $this->tell($write->connection, fn () => $this->report($write, $rows));
        }

        return $result;
    }

    /**
     * Called by Laravel before each statement of a watched connection.
     */
    private function beforeExecuting(string $sql, Connection $connection): void
    {
        // the statement waited for did not run (it could not be prepared, a listener threw…)
        $this->stopWaiting($connection);
        unset($this->expected[$connection], $this->outcomes[$connection]);

        if (!SqlStatement::mayWrite($sql) || $connection->pretending()) {
            return;
        }

        $write = $this->inspect($sql, $connection);
        if (!$write instanceof DirectWrite) {
            return;
        }

        if (null !== $write->unsupported) {
            $this->refuse($write, $write->unsupported);
        }

        $this->expected[$connection] = $write;
        $this->waitFor($write);
    }

    /**
     * Runs the statement and records its changes, in a transaction of its own when the application has not begun one.
     */
    private function audit(DirectWrite $write, WatchedStatement $statement): bool
    {
        $connection = $write->connection;
        $subscriber = $this->provider->getSubscriberOf($connection);
        $level = $connection->transactionLevel();
        $pdo = $connection->getPdo();
        $isAutoCommit = $subscriber->isAutoCommit($connection);
        $isOwnTransaction = $this->needsTransaction($connection);

        try {
            if ($isOwnTransaction) {
                $connection->beginTransaction();
                if ($connection->getPdo() !== $pdo) {
                    // the statement was prepared on a connection that is gone: Laravel runs it again on the new one
                    throw new \PDOException('The server has gone away.');
                }
            }

            [$result, $reason, $changes] = new ChangeRecorder($this->provider, $subscriber)->record($write, $statement, fn (string $reason) => $this->refuse($write, $reason));

            if ($isOwnTransaction) {
                $connection->commit();
            }

            if ($isAutoCommit) {
                // what the commit left: nothing, unless the connection does not tell its transactions
                $subscriber->flush($connection);
            }
        } catch (\Throwable $throwable) {
            if ($isOwnTransaction) {
                try {
                    $connection->rollBack($level);
                } catch (\Throwable) {
                    // the failure of the statement or of its audit is the one to report
                }
            } elseif ($statement->isExecuted()) {
                // the statement ran in the transaction of the application, which must not be committed without its entries
                $subscriber->refuseCommit($connection, $throwable);
            }

            if (0 === $level) {
                // Laravel may run it again on a new connection
                $this->expected[$connection] = $write;
            }

            throw $throwable;
        }

        unset($this->expected[$connection]);
        $this->restoreLastInsertId($write, $statement->getLastInsertId());
        if ($result) {
            $rows = $statement->changedRows();
            $this->tell($connection, fn () => null === $reason
                ? $this->dispatch($write, DirectQueryOutcome::Audited, null, $changes)
                : $this->report($write, $rows, $reason, $changes));
        }

        return $result;
    }

    /**
     * Gives the connection the last insert id of the statement back, which the reads of the auditor (MySQL, MariaDB) and
     * the audit entries have changed: PDO::lastInsertId() gives it to the application.
     */
    private function restoreLastInsertId(DirectWrite $write, ?string $lastInsertId): void
    {
        try {
            $pdo = $write->connection->getPdo();
            if (null === $lastInsertId || $pdo->lastInsertId() === $lastInsertId) {
                return;
            }

            if ('sqlite' === $write->connection->getDriverName()) {
                $pdo->exec('CREATE TEMP TABLE IF NOT EXISTS dh_auditor_last_insert_id (id INTEGER PRIMARY KEY)');
                $pdo->exec('INSERT INTO temp.dh_auditor_last_insert_id VALUES ('.(int) $lastInsertId.')');
                $pdo->exec('DELETE FROM temp.dh_auditor_last_insert_id');

                return;
            }

            // an INSERT without row is the only statement whose LAST_INSERT_ID(…) is given to the client
            $key = $write->connection->getQueryGrammar()->wrap($write->models[0]->getKeyName());
            $pdo->exec('0' === $lastInsertId ? 'DO 0' : \sprintf(
                'INSERT IGNORE INTO %s (%s) SELECT 1 FROM (SELECT LAST_INSERT_ID(%s) AS id) AS last WHERE id = 0',
                $write->statement->tableSql,
                $key,
                $lastInsertId,
            ));
        } catch (\Throwable) {
            // the statement is done, maybe committed: an exception would tell the contrary
        }
    }

    /**
     * Calls $outcome, which logs and dispatches what became of a statement, once Laravel is done with it (QueryExecuted):
     * an exception of a listener or of the logger thrown while the statement runs could be taken for a lost connection,
     * and the statement, already committed, run again.
     *
     * @param \Closure(): void $outcome
     */
    private function tell(Connection $connection, \Closure $outcome): void
    {
        if ($this->provider->isListeningTo($connection->getEventDispatcher())) {
            $this->outcomes[$connection] = $outcome;
        } else {
            $outcome();
        }
    }

    /**
     * Refuses a statement that cannot be audited, unless the `direct_queries_unsupported` option is "log": it then runs
     * without audit, and is reported once it has.
     *
     * @throws UnauditableQueryException
     */
    private function refuse(DirectWrite $write, string $reason): void
    {
        if (Configuration::DIRECT_QUERIES_UNSUPPORTED_THROW === $this->configuration()->getDirectQueriesUnsupported()) {
            throw new UnauditableQueryException($write->table, $write->entities(), $reason);
        }
    }

    /**
     * Has PDO build a WatchedStatement for the next statement it prepares.
     */
    private function waitFor(DirectWrite $write): void
    {
        $connection = $write->connection;

        try {
            // Laravel calls beforeExecuting() before it opens a connection closed by disconnect()
            $connection->reconnectIfMissingConnection();
            $this->stopWaiting($connection);
            $this->watchNextStatement($write, $connection->getPdo());

            // select() prepares its statement on the read server, if there is one
            if ($write->isSelect && $connection->getReadPdo() !== $connection->getPdo()) {
                $this->watchNextStatement($write->onReadServer(), $connection->getReadPdo());
            }
        } catch (\Throwable) {
            // a persistent PDO keeps its statement class, a connection that cannot be opened is for Laravel to report or
            // to try again: onQueryExecuted() reports the statement if it runs
        }
    }

    private function watchNextStatement(DirectWrite $write, \PDO $pdo): void
    {
        $statementClass = $pdo->getAttribute(\PDO::ATTR_STATEMENT_CLASS);
        $pdo->setAttribute(\PDO::ATTR_STATEMENT_CLASS, [WatchedStatement::class, [$this, $write]]);
        $this->statementClasses[$write->connection] = [
            ...$this->statementClasses[$write->connection] ?? [],
            [$pdo, \is_array($statementClass) ? $statementClass : [\PDOStatement::class]],
        ];
    }

    /**
     * Tells what became of the direct query that just ran, or reports one that did not run through a WatchedStatement: DB::unprepared(), a persistent PDO, a
     * connection lost and replaced before the statement ran, a statement another beforeExecuting() callback turned into
     * something else.
     */
    private function onQueryExecuted(QueryExecuted $event): void
    {
        $connection = $event->connection;
        $outcome = $this->outcomes[$connection] ?? null;
        if ($outcome instanceof \Closure) {
            unset($this->outcomes[$connection]);
            $outcome();

            return;
        }

        $write = $this->expected[$connection] ?? null;
        if (!$write instanceof DirectWrite) {
            return;
        }

        unset($this->expected[$connection]);
        $this->stopWaiting($connection);
        if (!$write->isAudit) {
            $this->report($write, null);

            return;
        }

        $reason = $write->unsupported ?? 'it ran on another connection than the one it was prepared for, or was rewritten';
        $subscriber = $this->provider->getSubscriberOf($connection);
        if (!$subscriber->isAutoCommit($connection)) {
            try {
                $this->refuse($write, $reason);
            } catch (UnauditableQueryException $exception) {
                // too late to refuse the statement, not its transaction
                $subscriber->refuseCommit($connection, $exception);

                throw $exception;
            }
        }

        $this->report($write, null, $reason);
    }

    /**
     * The statement when it is a direct query on the table of audited models, null otherwise.
     */
    private function inspect(string $sql, Connection $connection): ?DirectWrite
    {
        [$own, $others] = $this->tablesOf($connection);
        if (mb_strlen($sql) > self::CACHED_LENGTH) {
            // an INSERT of many rows is not read further than its table when it is not an audited one
            $table = SqlStatement::insertedTable($sql, $this->isMySQL($connection));
            if (null !== $table && !isset($own[$table]) && !isset($others[$table])) {
                return null;
            }
        }

        $statement = $this->parse($sql, $this->isMySQL($connection));
        if (!$statement instanceof SqlStatement) {
            return null;
        }

        $tables = array_values(array_filter($statement->tables, static fn (string $table): bool => isset($own[$table]) || isset($others[$table])));
        if ([] === $tables) {
            return null;
        }

        [$isAudited, $queried, $methods] = $this->readCallStack();
        if ($isAudited) {
            return null;
        }

        foreach ($tables as $table) {
            $models = array_values(array_filter(
                $this->modelsOf($own[$table] ?? [], $others[$table] ?? [], $queried),
                fn (Model $model): bool => Configuration::DIRECT_QUERIES_IGNORE !== $this->configuration()->getDirectQueries($model::class) && $this->changesAuditedColumns($statement, $model),
            ));
            if ([] !== $models) {
                return $this->write($statement, $sql, $connection, $table, $models, $methods);
            }
        }

        return null;
    }

    /**
     * @param non-empty-list<Model> $models  the audited models stored in the table
     * @param list<string>          $methods methods of the connection that run the statement
     */
    private function write(SqlStatement $statement, string $sql, Connection $connection, string $table, array $models, array $methods): DirectWrite
    {
        $isSelect = [] !== array_intersect(self::SELECT_METHODS, $methods);

        // the strongest mode of the models of the table applies, and its rows are those of a model audited that way
        $audited = array_values(array_filter($models, fn (Model $model): bool => Configuration::DIRECT_QUERIES_AUDIT === $this->configuration()->getDirectQueries($model::class)));
        if ([] === $audited) {
            return new DirectWrite($statement, $sql, $connection, $table, $models, isSelect: $isSelect);
        }

        return new DirectWrite($statement, $sql, $connection, $table, $audited, true, $this->unsupported($statement, $sql, $connection, $audited[0], \in_array('unprepared', $methods, true)), $isSelect);
    }

    /**
     * Why the changes of a statement cannot be audited, null when they can.
     */
    private function unsupported(SqlStatement $statement, string $sql, Connection $connection, Model $model, bool $isUnprepared): ?string
    {
        $driver = $connection->getDriverName();
        $isInsert = SqlStatement::INSERT === $statement->kind;

        return match (true) {
            !\in_array($driver, ['mysql', 'mariadb', 'pgsql', 'sqlite'], true) => \sprintf('the "%s" driver is not supported', $driver),
            $isUnprepared => 'it is run by unprepared()',
            null !== $statement->unsupported => $statement->unsupported,
            null !== $statement->refused => $statement->refused,
            !\is_string($model->getKeyName()) || '' === $model->getKeyName() => 'the model has no single primary key',
            \in_array(mb_strtolower($model->getKeyName()), $statement->assignedColumns, true) => 'it changes the primary key of the rows',
            !$isInsert && 'sqlite' === $driver && $statement->returning && $this->needsTransaction($connection) => 'SQLite cannot commit its transaction before the rows of its RETURNING clause are read: run it in a transaction',
            $this->isPersistent($connection) => 'its connection is persistent (PDO::ATTR_PERSISTENT)',
            $isInsert => $this->unsupportedInsert($statement, $sql, $connection, $model),
            default => null,
        };
    }

    /**
     * Why the rows of an INSERT cannot be read, null when they can.
     */
    private function unsupportedInsert(SqlStatement $statement, string $sql, Connection $connection, Model $model): ?string
    {
        $maxRows = $this->configuration()->getDirectQueriesMaxRows();
        if ($statement->insertedRows > $maxRows) {
            return \sprintf('it inserts more than %d rows ("direct_queries_max_rows" option)', $maxRows);
        }

        try {
            $connection->reconnectIfMissingConnection();
            $hasReturning = ChangeRecorder::hasInsertReturning($connection);
        } catch (\Throwable) {
            // for Laravel to report, or to try again
            return null;
        }

        if ($hasReturning) {
            return InsertReturning::of($statement) instanceof InsertReturning ? null : 'its RETURNING clause has a * after or within another item';
        }

        $key = mb_strtolower($model->getKeyName());

        return match (true) {
            'sqlite' === $connection->getDriverName() => 'SQLite has no RETURNING clause before its version 3.35',
            $statement->ignoresConflicts && 1 !== $statement->insertedRows => 'MySQL does not tell which rows an INSERT IGNORE inserted',
            null === $statement->insertedColumns => 'it does not name its columns, and MySQL has no RETURNING clause',
            \in_array($key, $statement->insertedColumns, true) => null === SqlStatement::insertedValues($sql, $key, true)
                ? 'it sets the primary key with a SELECT or an expression, and MySQL has no RETURNING clause'
                : null,
            !$model->getIncrementing() => 'it does not set the primary key, which is not auto-incremented, and MySQL has no RETURNING clause',
            default => null,
        };
    }

    /**
     * Whether a statement run now has to be audited in a transaction begun for it: the application has not begun one.
     */
    private function needsTransaction(Connection $connection): bool
    {
        if (!$this->provider->getSubscriberOf($connection)->isAutoCommit($connection)) {
            return false;
        }

        // a transaction begun with SQL is not known to Laravel, which would fail to begin another one; a connection not
        // opened yet, or closed, has none
        $pdo = $connection->getRawPdo();

        return $connection->transactionLevel() > 0 || !$pdo instanceof \PDO || !$pdo->inTransaction();
    }

    private function isPersistent(Connection $connection): bool
    {
        $options = $connection->getConfig('options');
        $pdo = $connection->getRawPdo();

        // PHP refuses a statement class of ours on a persistent connection
        return (\is_array($options) && (bool) ($options[\PDO::ATTR_PERSISTENT] ?? false))
            || ($pdo instanceof \PDO && (bool) $pdo->getAttribute(\PDO::ATTR_PERSISTENT));
    }

    /**
     * The audited models a statement on a table is about: the model of the Eloquent query it comes from, maybe on
     * another connection (Post::on('other')), otherwise those stored in that table of the connection.
     *
     * @param list<Model>              $own     models stored in the table, on the connection of the statement
     * @param list<Model>              $others  models of the other connections, in a table of the same name
     * @param null|class-string<Model> $queried
     *
     * @return list<Model>
     */
    private function modelsOf(array $own, array $others, ?string $queried): array
    {
        $models = array_values(array_filter([...$own, ...$others], fn (Model $model): bool => $model::class === $queried && $this->provider->isAudited($model)));

        return [] !== $models ? $models : array_values(array_filter($own, $this->provider->isAudited(...)));
    }

    /**
     * Who runs the statement: whether it is a model whose events the auditor hears, and the model of the Eloquent query
     * it comes from, if any, and the methods of the connection that run it.
     *
     * The frames of the connection, of the query builders and of the methods Eloquent splits a save into are followed up
     * to the first one of another kind: the model, when it saves itself. A query run by a listener or a cast of the
     * model has their frame in between.
     *
     * @return array{bool, null|class-string<Model>, list<string>}
     */
    private function readCallStack(): array
    {
        $queried = null;
        $methods = [];
        foreach (debug_backtrace(DEBUG_BACKTRACE_PROVIDE_OBJECT | DEBUG_BACKTRACE_IGNORE_ARGS, self::MAX_FRAMES) as $frame) {
            $object = $frame['object'] ?? null;
            if ($object === $this || (null === $object && !isset($frame['class'])) || (self::class === ($frame['class'] ?? null))) {
                continue;
            }

            if ($object instanceof EloquentBuilder) {
                $queried ??= $object->getModel()::class;

                continue;
            }

            if ($object instanceof Connection || $object instanceof QueryBuilder || $object instanceof Processor) {
                if ($object instanceof Connection) {
                    $methods[] = $frame['function'];
                }

                continue;
            }

            $isSave = $object instanceof Model && (
                \in_array($frame['function'], self::SAVE_METHODS, true)
                || ($object->exists && \in_array($frame['function'], self::INCREMENT_METHODS, true))
            );

            // a method of Eloquent between the save and its statement, as updateAndRefresh() since Laravel 13.50
            if (!$isSave && $object instanceof Model && Model::class === ($frame['class'] ?? null)) {
                continue;
            }

            // saveQuietly() and withoutEvents() replace the dispatcher of the models
            return [$isSave && $this->provider->isListeningTo(Model::getEventDispatcher()) && $this->provider->isAudited($object), $queried, $methods];
        }

        return [false, $queried, $methods];
    }

    /**
     * Whether the statement may change something the auditor records for $model: an UPDATE that only sets ignored
     * columns does not, as the same change made by a model.
     */
    private function changesAuditedColumns(SqlStatement $statement, Model $model): bool
    {
        if (SqlStatement::UPDATE !== $statement->kind || [] === $statement->assignedColumns) {
            return true;
        }

        $columns = $statement->assignedColumns;
        $deletedAt = method_exists($model, 'getDeletedAtColumn') ? $model->getDeletedAtColumn() : null;
        if (\is_string($deletedAt) && \in_array(mb_strtolower($deletedAt), $columns, true)) {
            // a soft delete is a removal
            return true;
        }

        if ($model->usesTimestamps() && 1 < \count($columns)) {
            // set by Laravel along with the other columns
            $columns = array_diff($columns, [mb_strtolower((string) $model->getUpdatedAtColumn())]);
        }

        $configuration = $this->configuration();
        $options = $configuration->getEntities()[$model::class];
        $ignored = [...$configuration->getIgnoredColumns(), ...\is_array($options['ignored_columns'] ?? null) ? $options['ignored_columns'] : []];
        $ignored = \array_map(mb_strtolower(...), array_filter($ignored, \is_string(...)));
        $audited = \is_array($options['audited_columns'] ?? null) ? \array_map(mb_strtolower(...), array_filter($options['audited_columns'], \is_string(...))) : null;

        return array_any($columns, static fn (string $column): bool => !\in_array($column, $ignored, true) && (null === $audited || \in_array($column, $audited, true)));
    }

    /**
     * Tells that a direct query ran without audit: a warning, unless the number of rows it changed is known to be 0,
     * and an event.
     *
     * @param null|string $reason why it could not be audited; null when the option asks for a warning only
     */
    private function report(DirectWrite $write, ?int $rows, ?string $reason = null, int $changes = 0): void
    {
        $reason ??= $write->unsupported;
        if (0 !== $rows) {
            $message = 'A direct {type} statement on "{table}" changed rows of {entities} without model event';
            $this->provider->getLogger()->warning(null === $reason ? $message.': its changes are not audited.' : $message.' and could not be audited ({reason}): '.(0 === $changes ? 'it ran without audit.' : 'its other changes are.'), [
                'type' => mb_strtoupper($write->statement->kind),
                'table' => $write->table,
                'entities' => implode(', ', $write->entities()),
                ...null === $reason ? [] : ['reason' => $reason],
                'rows' => $rows,
                'sql' => SqlStatement::redact($write->sql, $this->isMySQL($write->connection)),
            ]);
        }

        $this->dispatch($write, null === $reason ? DirectQueryOutcome::Reported : DirectQueryOutcome::NotAudited, $reason, $changes);
    }

    private function dispatch(DirectWrite $write, DirectQueryOutcome $outcome, ?string $reason, int $changes): void
    {
        $this->provider->getAuditor()->getEventDispatcher()->dispatch(new DirectQueryEvent($write->connection, $write->sql, $write->table, $write->entities(), $outcome, $reason, $changes));
    }

    /**
     * The audited models by table: those stored on $connection, and those of the other connections.
     *
     * @return array{array<string, list<Model>>, array<string, list<Model>>}
     */
    private function tablesOf(Connection $connection): array
    {
        $entities = \array_map(\strval(...), array_keys($this->configuration()->getEntities()));
        $default = Model::getConnectionResolver()?->getDefaultConnection();

        // the audited models, the default connection, its database and its prefix can change between two statements
        $version = implode("\0", [...$entities, '', $default, $connection->getDatabaseName(), $connection->getTablePrefix()]);
        if (isset($this->tables[$connection]) && $this->tables[$connection][0] === $version) {
            return [$this->tables[$connection][1], $this->tables[$connection][2]];
        }

        $own = [];
        $others = [];
        foreach ($entities as $entity) {
            // the changes of a pivot are associations of its parent
            if (!is_subclass_of($entity, Model::class) || is_subclass_of($entity, Pivot::class)) {
                continue;
            }

            $model = new $entity();
            $isOwn = $this->isStoredOn($model, $connection);
            foreach ($this->namesOf($model, $connection) as $name) {
                if ($isOwn) {
                    $own[$name][] = $model;
                } else {
                    $others[$name][] = $model;
                }
            }
        }

        $this->tables[$connection] = [$version, $own, $others];

        return [$own, $others];
    }

    private function isStoredOn(Model $model, Connection $connection): bool
    {
        $resolver = Model::getConnectionResolver();
        $name = $connection->getName();
        if (null === $resolver || null === $name) {
            // a connection made by hand has no name: the resolver knows it
            return null === $resolver || $resolver->connection($model->getConnectionName()) === $connection;
        }

        // "mysql::write" and "mysql::read" are the connection "mysql" on one of its servers
        return $this->withoutServer($model->getConnectionName() ?? $resolver->getDefaultConnection()) === $this->withoutServer($name);
    }

    private function withoutServer(?string $connection): ?string
    {
        return null === $connection ? null : preg_replace('~::(?:read|write|direct)$~', '', $connection);
    }

    /**
     * Names a statement of $connection may give to the table of $model: as Laravel writes it, with and without the
     * database or the schema it is looked for in by default.
     *
     * @return list<string>
     */
    private function namesOf(Model $model, Connection $connection): array
    {
        $name = SqlStatement::normalize((string) $connection->getQueryGrammar()->wrapTable($model->getTable()));
        $qualifiers = ['sqlite' === $connection->getDriverName() ? 'main' : mb_strtolower($connection->getDatabaseName())];
        if ('pgsql' === $connection->getDriverName()) {
            $searchPath = $connection->getConfig('search_path') ?? $connection->getConfig('schema') ?? 'public';
            $schemas = \is_string($searchPath) ? explode(',', $searchPath) : $searchPath;
            $qualifiers = \array_map(
                static fn (string $schema): string => mb_strtolower(mb_trim($schema, " \t\n\"'")),
                \is_array($schemas) ? array_filter($schemas, \is_string(...)) : [],
            );
        }

        if (!str_contains($name, '.')) {
            return [$name, ...\array_map(static fn (string $qualifier): string => $qualifier.'.'.$name, array_values($qualifiers))];
        }

        [$qualifier, $table] = explode('.', $name, 2);

        return \in_array($qualifier, $qualifiers, true) ? [$name, $table] : [$name];
    }

    private function parse(string $sql, bool $backslashEscapes): ?SqlStatement
    {
        if (mb_strlen($sql) > self::CACHED_LENGTH) {
            return SqlStatement::parse($sql, $backslashEscapes);
        }

        $key = ($backslashEscapes ? '1' : '0').$sql;
        if (\array_key_exists($key, $this->statements)) {
            return $this->statements[$key];
        }

        if (\count($this->statements) >= self::CACHE_SIZE) {
            // the oldest statement read goes first
            unset($this->statements[array_key_first($this->statements)]);
        }

        return $this->statements[$key] = SqlStatement::parse($sql, $backslashEscapes);
    }

    private function isMySQL(Connection $connection): bool
    {
        return \in_array($connection->getDriverName(), ['mysql', 'mariadb'], true);
    }

    private function configuration(): Configuration
    {
        $configuration = $this->provider->getConfiguration();
        \assert($configuration instanceof Configuration);

        return $configuration;
    }
}
