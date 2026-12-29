<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Eloquent\Auditing\DirectQuery;

/**
 * Prepared statement of a direct query: PDO builds one (PDO::ATTR_STATEMENT_CLASS) when the connection prepares the
 * statement the DirectQueryAuditor waits for. It hands its execution over to the auditor, with the values bound to it:
 * no event of Laravel comes between the preparation and the execution, nor tells how many rows a statement changed.
 *
 * The auditor may run an INSERT with a RETURNING clause of its own in its place (runInstead()): the application then
 * reads what it asked for from this statement as if it had run (giveBack()).
 *
 * @internal
 */
final class WatchedStatement extends \PDOStatement
{
    /** @var array<int|string, array{mixed, int}> values bound to the statement and their types, by position (from 1) or name */
    private array $bindings = [];

    /** @var null|array<mixed> */
    private ?array $params = null;

    /** @var array{int, int} default fetch mode of the application, and its column (PDO::FETCH_COLUMN) */
    private array $fetchMode = [\PDO::FETCH_BOTH, 0];

    private bool $isExecuted = false;

    private ?string $lastInsertId = null;

    private ?ReturnedRows $returned = null;

    private function __construct(private readonly DirectQueryAuditor $auditor, private readonly DirectWrite $write)
    {
        // the statements prepared next are none of its business
        $this->auditor->stopWaiting($this->write->connection);
    }

    #[\Override]
    public function bindValue(int|string $param, mixed $value, int $type = \PDO::PARAM_STR): bool
    {
        $this->bindings[$param] = [$value, $type];

        return parent::bindValue($param, $value, $type);
    }

    #[\Override]
    public function execute(?array $params = null): bool
    {
        $this->params = $params;
        $this->returned = null;
        $write = $this->auditor->writeOf($this->write, $this->queryString);

        return $write instanceof DirectWrite ? $this->auditor->run($write, $this) : parent::execute($params);
    }

    /**
     * Runs the statement, for the auditor.
     */
    public function runAsWritten(): bool
    {
        $result = parent::execute($this->params);
        $this->afterExecution();

        return $result;
    }

    /**
     * Runs $sql with the same values in place of the statement, for the auditor. Null when it fails without exception.
     */
    public function runInstead(string $sql): ?\PDOStatement
    {
        $statement = $this->write->connection->getPdo()->prepare($sql);
        foreach ($this->bindings as $param => [$value, $type]) {
            $statement->bindValue($param, $value, $type);
        }

        $result = $statement->execute($this->params);
        $this->afterExecution();

        return $result ? $statement : null;
    }

    /**
     * What the application gets from the statement run in place of this one.
     */
    public function giveBack(ReturnedRows $returned): void
    {
        $this->returned = $returned;
    }

    /**
     * @return array<int|string, mixed> values bound to the statement, by position (from 1) or name
     */
    public function getValues(): array
    {
        return array_map(static fn (array $binding): mixed => $binding[0], $this->bindings);
    }

    public function isExecuted(): bool
    {
        return $this->isExecuted;
    }

    /**
     * The last insert id of the connection once an INSERT has run, before any other statement; null for another statement
     * and on PostgreSQL.
     */
    public function getLastInsertId(): ?string
    {
        return $this->lastInsertId;
    }

    public function setLastInsertId(string $lastInsertId): void
    {
        $this->lastInsertId = $lastInsertId;
    }

    /**
     * The number of rows the statement changed, null when PDO does not know it.
     */
    public function changedRows(): ?int
    {
        // with a RETURNING clause, SQLite counts the rows once they are all read
        return !$this->returned instanceof ReturnedRows && 0 < parent::columnCount() && 'sqlite' === $this->write->connection->getDriverName() ? null : $this->rowCount();
    }

    #[\Override]
    public function rowCount(): int
    {
        return $this->returned instanceof ReturnedRows ? $this->returned->count : parent::rowCount();
    }

    #[\Override]
    public function columnCount(): int
    {
        return $this->returned instanceof ReturnedRows ? $this->returned->columnCount : parent::columnCount();
    }

    #[\Override]
    public function setFetchMode(int $mode, mixed ...$args): true
    {
        $this->fetchMode = [$mode, \is_int($args[0] ?? null) ? $args[0] : 0];

        return parent::setFetchMode($mode, ...$args);
    }

    #[\Override]
    public function fetch(int $mode = \PDO::FETCH_DEFAULT, int $cursorOrientation = \PDO::FETCH_ORI_NEXT, int $cursorOffset = 0): mixed
    {
        if (!$this->returned instanceof ReturnedRows) {
            return parent::fetch($mode, $cursorOrientation, $cursorOffset);
        }

        return $this->returned->next(...$this->modeOf($mode));
    }

    #[\Override]
    public function fetchAll(int $mode = \PDO::FETCH_DEFAULT, mixed ...$args): array
    {
        if (!$this->returned instanceof ReturnedRows) {
            return parent::fetchAll($mode, ...$args);
        }

        return $this->returned->all(...$this->modeOf($mode, $args[0] ?? null));
    }

    #[\Override]
    public function fetchColumn(int $column = 0): mixed
    {
        return $this->returned instanceof ReturnedRows ? $this->returned->next(\PDO::FETCH_COLUMN, $column) : parent::fetchColumn($column);
    }

    #[\Override]
    public function getIterator(): \Iterator
    {
        return $this->returned instanceof ReturnedRows ? new \ArrayIterator($this->fetchAll()) : parent::getIterator();
    }

    #[\Override]
    public function nextRowset(): bool
    {
        return !$this->returned instanceof ReturnedRows && parent::nextRowset();
    }

    #[\Override]
    public function closeCursor(): bool
    {
        $this->returned?->close();

        return parent::closeCursor();
    }

    /**
     * @return array{int, int}
     */
    private function modeOf(int $mode, mixed $column = null): array
    {
        return \PDO::FETCH_DEFAULT === $mode ? $this->fetchMode : [$mode, \is_int($column) ? $column : 0];
    }

    private function afterExecution(): void
    {
        $this->isExecuted = true;
        if (SqlStatement::INSERT !== $this->write->statement->kind || 'pgsql' === $this->write->connection->getDriverName()) {
            return;
        }

        // the next statement run on the connection changes it (MySQL, MariaDB), or the next INSERT (SQLite)
        $lastInsertId = $this->write->connection->getPdo()->lastInsertId();
        $this->lastInsertId = false === $lastInsertId ? null : $lastInsertId;
    }
}
