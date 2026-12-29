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
 * Watches the UPDATE, DELETE and TRUNCATE statements run on the tables of the audited models without the model events
 * the auditor hears ("direct queries": query builder, relations, raw SQL, models saved quietly).
 *
 * With `direct_queries: 'warn'` (option of the provider, or of the model), each of them that changed rows is reported
 * by a warning on the logger of the provider.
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

    /** Frames of the call stack between the statement and the model that runs it, at most. */
    private const int MAX_FRAMES = 25;

    /** Methods of a model that run a statement between two events. */
    private const array SAVE_METHODS = ['performInsert', 'insertAndSetId', 'performUpdate', 'performDeleteOnModel', 'runSoftDelete'];

    /** Those that only fire events on a model that exists, and change every row of the query otherwise. */
    private const array INCREMENT_METHODS = ['incrementOrDecrement', 'incrementOrDecrementEach'];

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
     * PDO whose statement class is replaced, with its former class, by connection.
     *
     * @var \WeakMap<Connection, array{\PDO, array<mixed>}>
     */
    private \WeakMap $statementClasses;

    public function __construct(private readonly EloquentProvider $provider)
    {
        $this->tables = new \WeakMap();
        $this->expected = new \WeakMap();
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
        $this->tables = new \WeakMap();
    }

    /**
     * Gives the PDO of the connection its statement class back.
     */
    public function stopWaiting(Connection $connection): void
    {
        if (!isset($this->statementClasses[$connection])) {
            return;
        }

        [$pdo, $statementClass] = $this->statementClasses[$connection];
        unset($this->statementClasses[$connection]);
        $pdo->setAttribute(\PDO::ATTR_STATEMENT_CLASS, $statementClass);
    }

    /**
     * Runs a direct query in place of its statement.
     *
     * @param \Closure(): bool $execute  runs the statement
     * @param \Closure(): ?int $rowCount the number of rows it changed, once run; null when it is not known
     */
    public function run(DirectWrite $write, \Closure $execute, \Closure $rowCount): bool
    {
        $result = $execute();
        // still expected when it throws: Laravel may run it again on a new connection (see onQueryExecuted())
        unset($this->expected[$write->connection]);
        if (!$result) {
            return false;
        }

        // the rows changed by a statement that was not read (TRUNCATE, several tables, a CTE…) are not known
        $this->warn($write, null === $write->statement->unsupported ? $rowCount() : null);

        return true;
    }

    /**
     * Called by Laravel before each statement of a watched connection.
     */
    private function beforeExecuting(string $sql, Connection $connection): void
    {
        // the statement waited for did not run (it could not be prepared, a listener threw…)
        $this->stopWaiting($connection);
        unset($this->expected[$connection]);

        if (!SqlStatement::mayWrite($sql) || $connection->pretending()) {
            return;
        }

        $write = $this->inspect($sql, $connection);
        if (!$write instanceof DirectWrite) {
            return;
        }

        $this->expected[$connection] = $write;
        $this->waitFor($write);
    }

    /**
     * Has PDO build a WatchedStatement for the next statement it prepares.
     */
    private function waitFor(DirectWrite $write): void
    {
        try {
            // Laravel calls beforeExecuting() before it opens a connection closed by disconnect()
            $write->connection->reconnectIfMissingConnection();
            $pdo = $write->connection->getPdo();
            $statementClass = $pdo->getAttribute(\PDO::ATTR_STATEMENT_CLASS);
            $pdo->setAttribute(\PDO::ATTR_STATEMENT_CLASS, [WatchedStatement::class, [$this, $write]]);
        } catch (\Throwable) {
            // a persistent PDO keeps its statement class, a connection that cannot be opened is for Laravel to report or
            // to try again: onQueryExecuted() reports the statement if it runs
            return;
        }

        $this->statementClasses[$write->connection] = [$pdo, \is_array($statementClass) ? $statementClass : [\PDOStatement::class]];
    }

    /**
     * Reports a direct query that did not run through a WatchedStatement: DB::unprepared(), a persistent PDO, a
     * connection lost and replaced before the statement ran, a statement rewritten by another beforeExecuting() callback.
     */
    private function onQueryExecuted(QueryExecuted $event): void
    {
        $connection = $event->connection;
        $write = $this->expected[$connection] ?? null;
        if (!$write instanceof DirectWrite) {
            return;
        }

        unset($this->expected[$connection]);
        $this->stopWaiting($connection);
        $this->warn($write, null);
    }

    /**
     * The statement when it is a direct query on the table of audited models, null otherwise.
     */
    private function inspect(string $sql, Connection $connection): ?DirectWrite
    {
        $statement = $this->parse($sql, $this->isMySQL($connection));
        if (!$statement instanceof SqlStatement) {
            return null;
        }

        [$own, $others] = $this->tablesOf($connection);
        $tables = array_values(array_filter($statement->tables, static fn (string $table): bool => isset($own[$table]) || isset($others[$table])));
        if ([] === $tables) {
            return null;
        }

        [$isAudited, $queried] = $this->readCallStack();
        if ($isAudited) {
            return null;
        }

        foreach ($tables as $table) {
            $models = array_values(array_filter(
                $this->modelsOf($own[$table] ?? [], $others[$table] ?? [], $queried),
                fn (Model $model): bool => Configuration::DIRECT_QUERIES_IGNORE !== $this->configuration()->getDirectQueries($model::class) && $this->changesAuditedColumns($statement, $model),
            ));
            if ([] !== $models) {
                return new DirectWrite($statement, $sql, $connection, $table, $models);
            }
        }

        return null;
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
     * it comes from, if any.
     *
     * The frames of the connection and of the query builders are followed up to the first one of another object: the
     * model, when it saves itself. A query run by a listener or a cast of the model has their frame in between.
     *
     * @return array{bool, null|class-string<Model>}
     */
    private function readCallStack(): array
    {
        $queried = null;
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
                continue;
            }

            $isSave = $object instanceof Model && (
                \in_array($frame['function'], self::SAVE_METHODS, true)
                || ($object->exists && \in_array($frame['function'], self::INCREMENT_METHODS, true))
            );

            // saveQuietly() and withoutEvents() replace the dispatcher of the models
            return [$isSave && $this->provider->isListeningTo(Model::getEventDispatcher()) && $this->provider->isAudited($object), $queried];
        }

        return [false, $queried];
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
        $ignored = array_map(mb_strtolower(...), array_filter($ignored, is_string(...)));
        $audited = \is_array($options['audited_columns'] ?? null) ? array_map(mb_strtolower(...), array_filter($options['audited_columns'], is_string(...))) : null;

        return array_any($columns, static fn (string $column): bool => !\in_array($column, $ignored, true) && (null === $audited || \in_array($column, $audited, true)));
    }

    /**
     * Logs a direct query that changed rows, unless their number is known to be 0.
     */
    private function warn(DirectWrite $write, ?int $rows): void
    {
        if (0 === $rows) {
            return;
        }

        $this->provider->getLogger()->warning('A direct {type} statement on "{table}" changed rows of {entities} without model event: its changes are not audited.', [
            'type' => mb_strtoupper($write->statement->kind),
            'table' => $write->table,
            'entities' => $write->entities(),
            'rows' => $rows,
            'sql' => SqlStatement::redact($write->sql, $this->isMySQL($write->connection)),
        ]);
    }

    /**
     * The audited models by table: those stored on $connection, and those of the other connections.
     *
     * @return array{array<string, list<Model>>, array<string, list<Model>>}
     */
    private function tablesOf(Connection $connection): array
    {
        $entities = array_map(strval(...), array_keys($this->configuration()->getEntities()));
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
            $qualifiers = array_map(
                static fn (string $schema): string => mb_strtolower(mb_trim($schema, " \t\n\"'")),
                \is_array($schemas) ? array_filter($schemas, is_string(...)) : [],
            );
        }

        if (!str_contains($name, '.')) {
            return [$name, ...array_map(static fn (string $qualifier): string => $qualifier.'.'.$name, array_values($qualifiers))];
        }

        [$qualifier, $table] = explode('.', $name, 2);

        return \in_array($qualifier, $qualifiers, true) ? [$name, $table] : [$name];
    }

    private function parse(string $sql, bool $backslashEscapes): ?SqlStatement
    {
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
