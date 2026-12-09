<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Eloquent\Tests\Persistence\Reader\Filter;

use DH\Auditor\Exception\InvalidArgumentException;
use DH\Auditor\Provider\Eloquent\Persistence\Reader\Filter\DateRangeFilter;
use DH\Auditor\Provider\Eloquent\Persistence\Reader\Filter\SimpleFilter;
use DH\Auditor\Provider\Eloquent\Persistence\Reader\Query;
use DH\Auditor\Provider\Eloquent\Persistence\Reader\Reader;
use DH\Auditor\Provider\Eloquent\Tests\Fixtures\Model\Author;
use DH\Auditor\Provider\Eloquent\Tests\Traits\Schema\BlogSchemaSetupTrait;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[Small]
final class DateRangeFilterTest extends TestCase
{
    use BlogSchemaSetupTrait;

    public function testMinAndMaxBounds(): void
    {
        $min = new \DateTimeImmutable('2020-01-01 00:00:00');
        $max = new \DateTimeImmutable('2020-12-31 23:59:59');
        $filter = new DateRangeFilter(Query::CREATED_AT, $min, $max);
        $sql = $filter->getSQL();
        $this->assertStringContainsString('>=', $sql['sql']);
        $this->assertStringContainsString('<=', $sql['sql']);
        $this->assertSame('2020-01-01 00:00:00', $sql['params']['min_created_at']);
        $this->assertSame('2020-12-31 23:59:59', $sql['params']['max_created_at']);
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
    }

    public function testBoundsWithMicrosecondsSplitASecond(): void
    {
        $reader = new Reader($this->provider);
        $id = $reader->createQuery(Author::class)->execute()[0]->id;
        $this->provider->getStorageServiceForEntity(Author::class)->getConnection()
            ->table($reader->getEntityAuditTableName(Author::class))
            ->where('id', $id)
            ->update(['created_at' => '2026-12-31 23:59:59.500000'])
        ;

        $matching = static fn (?string $min, ?string $max): int => $reader
            ->createQuery(Author::class)
            ->addFilter(new SimpleFilter(Query::ID, (string) $id))
            ->addFilter(new DateRangeFilter(Query::CREATED_AT, null === $min ? null : new \DateTimeImmutable($min), null === $max ? null : new \DateTimeImmutable($max)))
            ->count()
        ;

        $this->assertSame(1, $matching('2026-12-31 00:00:00', '2026-12-31 23:59:59.999999'), 'An entry of the last second is included.');
        $this->assertSame(1, $matching('2026-12-31 23:59:59', null), 'A bound without microseconds includes its whole second.');
        $this->assertSame(0, $matching('2026-12-31 23:59:59.600000', null), 'A minimum with microseconds leaves out the earlier entries of its second.');
        $this->assertSame(0, $matching(null, '2026-12-31 23:59:59.400000'), 'A maximum with microseconds leaves out the later entries of its second.');
        $this->assertSame(1, $matching('2026-12-31 23:59:59.400000', '2026-12-31 23:59:59.600000'));
    }
}
