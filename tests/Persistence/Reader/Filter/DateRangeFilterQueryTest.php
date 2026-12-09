<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Eloquent\Tests\Persistence\Reader\Filter;

use DH\Auditor\Provider\Eloquent\Persistence\Reader\Filter\DateRangeFilter;
use DH\Auditor\Provider\Eloquent\Persistence\Reader\Filter\SimpleFilter;
use DH\Auditor\Provider\Eloquent\Persistence\Reader\Query;
use DH\Auditor\Provider\Eloquent\Persistence\Reader\Reader;
use DH\Auditor\Provider\Eloquent\Tests\Fixtures\Model\Author;
use DH\Auditor\Provider\Eloquent\Tests\Traits\Schema\BlogSchemaSetupTrait;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/**
 * DateRangeFilter on the audit table: created_at keeps microseconds.
 *
 * @internal
 */
#[Small]
final class DateRangeFilterQueryTest extends TestCase
{
    use BlogSchemaSetupTrait;

    public function testBoundsWithMicrosecondsSplitASecond(): void
    {
        $matching = $this->matchingWithCreatedAt('2026-12-31 23:59:59.500000');

        $this->assertSame(1, $matching('2026-12-31 00:00:00', '2026-12-31 23:59:59.999999'), 'An entry of the last second is included.');
        $this->assertSame(1, $matching('2026-12-31 23:59:59', null), 'A minimum without microseconds includes its whole second.');
        $this->assertSame(0, $matching('2026-12-31 23:59:59.600000', null), 'A minimum with microseconds leaves out the earlier entries of its second.');
        $this->assertSame(0, $matching(null, '2026-12-31 23:59:59.400000'), 'A maximum with microseconds leaves out the later entries of its second.');
        $this->assertSame(1, $matching('2026-12-31 23:59:59.400000', '2026-12-31 23:59:59.600000'));
    }

    /**
     * Without microseconds: a legacy row, kept as written in the text of SQLite.
     */
    #[TestWith(['2026-12-31 23:59:59.000000'])]
    #[TestWith(['2026-12-31 23:59:59'])]
    public function testBothBoundsIncludeAnEntryOfTheirOwnSecond(string $createdAt): void
    {
        $matching = $this->matchingWithCreatedAt($createdAt);

        $this->assertSame(1, $matching(null, '2026-12-31 23:59:59'));
        $this->assertSame(1, $matching('2026-12-31 23:59:59', null));
        $this->assertSame(1, $matching('2026-12-31 23:59:59', '2026-12-31 23:59:59'));
    }

    /**
     * @return \Closure(?string, ?string): int the number of entries between the bounds, among one entry created at $createdAt
     */
    private function matchingWithCreatedAt(string $createdAt): \Closure
    {
        $reader = new Reader($this->provider);
        $id = $reader->createQuery(Author::class)->execute()[0]->id;
        $this->provider->getStorageServiceForEntity(Author::class)->getConnection()
            ->table($reader->getEntityAuditTableName(Author::class))
            ->where('id', $id)
            ->update(['created_at' => $createdAt])
        ;

        return static fn (?string $min, ?string $max): int => $reader
            ->createQuery(Author::class)
            ->addFilter(new SimpleFilter(Query::ID, (string) $id))
            ->addFilter(new DateRangeFilter(Query::CREATED_AT, null === $min ? null : new \DateTimeImmutable($min), null === $max ? null : new \DateTimeImmutable($max)))
            ->count()
        ;
    }
}
