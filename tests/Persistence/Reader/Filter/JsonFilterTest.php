<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Eloquent\Tests\Persistence\Reader\Filter;

use DH\Auditor\Exception\InvalidArgumentException;
use DH\Auditor\Provider\Eloquent\Persistence\Reader\Filter\JsonFilter;
use DH\Auditor\Provider\Eloquent\Persistence\Reader\Query;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[Small]
final class JsonFilterTest extends TestCase
{
    public function testNameIsAlwaysJson(): void
    {
        $filter = new JsonFilter('extra_data', 'department', 'engineering');
        $this->assertSame(Query::JSON, $filter->getName());
    }

    public function testEqualityOperator(): void
    {
        $filter = new JsonFilter('extra_data', 'department', 'engineering');
        $sql = $filter->getSQL();
        $this->assertStringContainsString('LIKE', $sql['sql']);
        $this->assertStringContainsString('department', (string) array_values($sql['params'])[0]);
    }

    public function testLikeOperator(): void
    {
        $filter = new JsonFilter('extra_data', 'department', 'eng', 'LIKE');
        $sql = $filter->getSQL();
        $this->assertStringContainsString('LIKE', $sql['sql']);
    }

    public function testIsNullOperator(): void
    {
        $filter = new JsonFilter('extra_data', 'department', null, 'IS NULL');
        $sql = $filter->getSQL();
        $this->assertStringContainsString('IS NULL', $sql['sql']);
        $this->assertSame([], $sql['params']);
    }

    public function testIsNotNullOperator(): void
    {
        $filter = new JsonFilter('extra_data', 'department', null, 'IS NOT NULL');
        $sql = $filter->getSQL();
        $this->assertStringContainsString('IS NOT NULL', $sql['sql']);
    }

    public function testInOperator(): void
    {
        $filter = new JsonFilter('extra_data', 'status', ['active', 'pending'], 'IN');
        $sql = $filter->getSQL();
        $this->assertStringContainsString('OR', $sql['sql']);
        $this->assertCount(2, $sql['params']);
    }

    public function testNotInOperator(): void
    {
        $filter = new JsonFilter('extra_data', 'status', ['deleted', 'archived'], 'NOT IN');
        $sql = $filter->getSQL();
        $this->assertStringContainsString('AND', $sql['sql']);
        $this->assertCount(2, $sql['params']);
    }

    public function testInvalidOperatorThrows(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new JsonFilter('extra_data', 'key', 'value', 'INVALID');
    }

    public function testInOperatorRequiresArrayThrows(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new JsonFilter('extra_data', 'key', 'not-an-array', 'IN');
    }
}
