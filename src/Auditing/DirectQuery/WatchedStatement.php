<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Eloquent\Auditing\DirectQuery;

/**
 * Prepared statement of a direct query: PDO builds one (PDO::ATTR_STATEMENT_CLASS) when the connection prepares the
 * statement the DirectQueryAuditor waits for. It hands its execution over to the auditor, with the values bound to it:
 * no event of Laravel comes between the preparation and the execution, nor tells how many rows a statement changed.
 *
 * @internal
 */
final class WatchedStatement extends \PDOStatement
{
    /** @var array<int|string, mixed> values bound to the statement, by position (from 1) or name */
    private array $values = [];

    private function __construct(private readonly DirectQueryAuditor $auditor, private readonly DirectWrite $write)
    {
        // the statements prepared next are none of its business
        $this->auditor->stopWaiting($this->write->connection);
    }

    #[\Override]
    public function bindValue(int|string $param, mixed $value, int $type = \PDO::PARAM_STR): bool
    {
        $this->values[$param] = $value;

        return parent::bindValue($param, $value, $type);
    }

    #[\Override]
    public function execute(?array $params = null): bool
    {
        $write = $this->auditor->writeOf($this->write, $this->queryString);
        if (!$write instanceof DirectWrite) {
            return parent::execute($params);
        }

        return $this->auditor->run($write, fn (): bool => parent::execute($params), $this->changedRows(...), $this->values);
    }

    /**
     * The number of rows the statement changed, null when PDO does not know it.
     */
    private function changedRows(): ?int
    {
        // with a RETURNING clause, SQLite counts the rows once they are all read
        return 0 < $this->columnCount() && 'sqlite' === $this->write->connection->getDriverName() ? null : $this->rowCount();
    }
}
