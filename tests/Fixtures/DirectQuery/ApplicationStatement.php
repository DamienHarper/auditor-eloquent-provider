<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Eloquent\Tests\Fixtures\DirectQuery;

/**
 * Statement class an application gives to its PDO.
 */
final class ApplicationStatement extends \PDOStatement
{
    private function __construct(public readonly string $name) {}
}
