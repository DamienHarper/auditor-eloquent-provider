<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Eloquent\Tests\Fixtures\DirectQuery;

/**
 * A PDO whose server is gone when a transaction begins.
 */
final class LostPdo extends \PDO
{
    public function beginTransaction(): bool
    {
        throw new \PDOException('server has gone away');
    }

    public function exec(string $statement): false|int
    {
        // Laravel 13 begins the transactions of SQLite this way
        return str_starts_with($statement, 'BEGIN') ? throw new \PDOException('server has gone away') : parent::exec($statement);
    }
}
