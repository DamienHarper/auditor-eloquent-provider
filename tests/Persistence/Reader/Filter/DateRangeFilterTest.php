<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Eloquent\Tests\Persistence\Reader\Filter;

use DH\Auditor\Exception\InvalidArgumentException;
use DH\Auditor\Provider\Eloquent\Persistence\Reader\Filter\DateRangeFilter;
use DH\Auditor\Provider\Eloquent\Persistence\Reader\Query;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[Small]
final class DateRangeFilterTest extends TestCase
{
    public function testMinAndMaxBounds(): void
    {
        $min = new \DateTimeImmutable('2020-01-01 00:00:00');
        $max = new \DateTimeImmutable('2020-12-31 23:59:59');
        $filter = new DateRangeFilter(Query::CREATED_AT, $min, $max);
        $sql = $filter->getSQL();
        $this->assertStringContainsString('>=', $sql['sql']);
        $this->assertStringContainsString('<=', $sql['sql']);
        $this->assertSame('2020-01-01 00:00:00', $sql['params']['min_created_at']);
        $this->assertSame('2020-12-31 23:59:59.000000', $sql['params']['max_created_at']);
    }

    public function testMinBoundOnly(): void
    {
        $min = new \DateTimeImmutable('2021-01-01');
        $filter = new DateRangeFilter(Query::CREATED_AT, $min);
        $sql = $filter->getSQL();
        $this->assertStringContainsString('>=', $sql['sql']);
        $this->assertStringNotContainsString('<=', $sql['sql']);
    }

    public function testMaxBoundOnly(): void
    {
        $max = new \DateTimeImmutable('2021-12-31');
        $filter = new DateRangeFilter(Query::CREATED_AT, null, $max);
        $sql = $filter->getSQL();
        $this->assertStringNotContainsString('>=', $sql['sql']);
        $this->assertStringContainsString('<=', $sql['sql']);
    }

    public function testMinLaterThanMaxThrows(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new DateRangeFilter(
            Query::CREATED_AT,
            new \DateTimeImmutable('2022-01-01'),
            new \DateTimeImmutable('2020-01-01'),
        );
    }

    public function testGetMinMaxValues(): void
    {
        $min = new \DateTimeImmutable('2020-01-01');
        $max = new \DateTimeImmutable('2021-01-01');
        $filter = new DateRangeFilter(Query::CREATED_AT, $min, $max);
        $this->assertSame($min, $filter->getMinValue());
        $this->assertSame($max, $filter->getMaxValue());
    }

    public function testBoundsKeepTheirMicroseconds(): void
    {
        $filter = new DateRangeFilter(Query::CREATED_AT, new \DateTimeImmutable('2026-12-31 00:00:00'), new \DateTimeImmutable('2026-12-31 23:59:59.999999'));

        $this->assertSame(['min_created_at' => '2026-12-31 00:00:00', 'max_created_at' => '2026-12-31 23:59:59.999999'], $filter->getSQL()['params']);
        $this->assertSame('2026-12-31 00:00:00.250000', new DateRangeFilter(Query::CREATED_AT, new \DateTimeImmutable('2026-12-31 00:00:00.25'))->getSQL()['params']['min_created_at']);
    }
}
