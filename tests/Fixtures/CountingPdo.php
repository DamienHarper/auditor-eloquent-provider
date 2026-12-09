<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Eloquent\Tests\Fixtures;

/**
 * A PDO that counts the statements it prepares.
 */
final class CountingPdo extends \PDO
{
    public int $prepared = 0;

    public function prepare(string $query, array $options = []): false|\PDOStatement
    {
        ++$this->prepared;

        return parent::prepare($query, $options);
    }
}
