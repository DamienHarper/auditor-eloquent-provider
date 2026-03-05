<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Eloquent\Tests\Persistence\Reader\Filter;

use DH\Auditor\Exception\InvalidArgumentException;
use DH\Auditor\Provider\Eloquent\Persistence\Reader\Filter\RangeFilter;
use DH\Auditor\Provider\Eloquent\Persistence\Reader\Query;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[Small]
final class RangeFilterTest extends TestCase
{
    public function testMinAndMaxBounds(): void
    {
        $filter = new RangeFilter(Query::ID, 1, 5);
        $sql = $filter->getSQL();
        $this->assertStringContainsString('>=', $sql['sql']);
        $this->assertStringContainsString('<=', $sql['sql']);
        $this->assertSame(1, $sql['params']['min_id']);
        $this->assertSame(5, $sql['params']['max_id']);
    }

    public function testMinBoundOnly(): void
    {
        $filter = new RangeFilter(Query::ID, 3);
        $sql = $filter->getSQL();
        $this->assertStringContainsString('>=', $sql['sql']);
        $this->assertStringNotContainsString('<=', $sql['sql']);
        $this->assertSame(3, $sql['params']['min_id']);
    }

    public function testMaxBoundOnly(): void
    {
        $filter = new RangeFilter(Query::ID, null, 10);
        $sql = $filter->getSQL();
        $this->assertStringNotContainsString('>=', $sql['sql']);
        $this->assertStringContainsString('<=', $sql['sql']);
        $this->assertSame(10, $sql['params']['max_id']);
    }

    public function testNoBoundsThrows(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new RangeFilter(Query::ID, null);
    }

    public function testGetMinMaxValues(): void
    {
        $filter = new RangeFilter(Query::ID, 2, 8);
        $this->assertSame(2, $filter->getMinValue());
        $this->assertSame(8, $filter->getMaxValue());
    }
}
