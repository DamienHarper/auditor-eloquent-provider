<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Eloquent\Auditing\DirectQuery;

/**
 * Prepared statement of a direct query: PDO builds one (PDO::ATTR_STATEMENT_CLASS) when the connection prepares the
 * statement the DirectQueryAuditor waits for. It tells when that statement runs, and how many rows it changed, which
 * no event of Laravel does.
 *
 * @internal
 */
final class WatchedStatement extends \PDOStatement
{
    private function __construct(private readonly DirectQueryAuditor $auditor, private readonly DirectWrite $write)
    {
        // the statements prepared next are none of its business
        $this->auditor->stopWaiting($this->write->connection);
    }

    #[\Override]
    public function execute(?array $params = null): bool
    {
        // a statement prepared on the PDO in place of the one waited for (whose preparation failed) is left alone; the one
        // waited for may have got a comment since (SQL commenters)
        if (!str_contains($this->queryString, $this->write->sql)) {
            return parent::execute($params);
        }

        return $this->auditor->run($this->write, fn (): bool => parent::execute($params), $this->rowCount(...));
    }
}
