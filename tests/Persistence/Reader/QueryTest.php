<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Eloquent\Tests\Persistence\Reader;

use DH\Auditor\Exception\InvalidArgumentException;
use DH\Auditor\Model\Entry;
use DH\Auditor\Model\TransactionType;
use DH\Auditor\Provider\Eloquent\Persistence\Reader\Filter\NullFilter;
use DH\Auditor\Provider\Eloquent\Persistence\Reader\Filter\RangeFilter;
use DH\Auditor\Provider\Eloquent\Persistence\Reader\Filter\SimpleFilter;
use DH\Auditor\Provider\Eloquent\Persistence\Reader\Query;
use DH\Auditor\Provider\Eloquent\Tests\Traits\Schema\BlogSchemaSetupTrait;
use Illuminate\Database\Capsule\Manager;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[Small]
final class QueryTest extends TestCase
{
    use BlogSchemaSetupTrait;

    public function testQueryExecuteReturnsEntries(): void
    {
        $entries = $this->newQuery()->execute();
        $this->assertNotEmpty($entries);
        $this->assertContainsOnlyInstancesOf(Entry::class, $entries);
    }

    public function testQueryCount(): void
    {
        $count = $this->newQuery()->count();
        $this->assertSame(5, $count); // 3 inserts + 1 update + 1 delete
    }

    public function testAddFilterByType(): void
    {
        $query = $this->newQuery();
        $query->addFilter(new SimpleFilter(Query::TYPE, TransactionType::INSERT));

        $entries = $query->execute();
        $this->assertCount(3, $entries);
        foreach ($entries as $entry) {
            $this->assertSame(TransactionType::INSERT, $entry->type);
        }
    }

    public function testAddOrderBy(): void
    {
        $query = $this->newQuery();
        $query->addOrderBy(Query::ID, 'ASC');

        $entries = $query->execute();

        $ids = \array_map(static fn (Entry $e): ?int => $e->id, $entries);
        $sorted = $ids;
        sort($sorted);
        $this->assertSame($sorted, $ids);
    }

    public function testResetOrderBy(): void
    {
        $query = $this->newQuery();
        $query->addOrderBy(Query::ID, 'DESC');
        $query->resetOrderBy();
        $this->assertSame([], $query->getOrderBy());
    }

    public function testLimit(): void
    {
        $query = $this->newQuery();
        $query->limit(2);

        $entries = $query->execute();
        $this->assertCount(2, $entries);
    }

    public function testLimitWithOffset(): void
    {
        // Full list in ASC order
        $all = $this->newQuery();
        $all->addOrderBy(Query::ID, 'ASC');

        $allEntries = $all->execute();

        // Page starting at offset=1
        $query = $this->newQuery();
        $query->addOrderBy(Query::ID, 'ASC');
        $query->limit(2, 1);

        $paged = $query->execute();

        $this->assertCount(2, $paged);
        // First entry at offset=1 should be the second overall
        $this->assertSame($allEntries[1]->id, $paged[0]->id);
    }

    public function testInvalidOrderByDirectionThrows(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->newQuery()->addOrderBy(Query::ID, 'INVALID');
    }

    public function testNegativeLimitThrows(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->newQuery()->limit(-1);
    }

    public function testNullFilter(): void
    {
        $query = $this->newQuery();
        $query->addFilter(new NullFilter(Query::USER_ID));
        // In test setup, user provider always returns a user, so blame_id should never be null
        $count = $query->count();
        $this->assertSame(0, $count);
    }

    public function testSupportedFilters(): void
    {
        $supported = $this->newQuery()->getSupportedFilters();
        $this->assertContains(Query::TYPE, $supported);
        $this->assertContains(Query::OBJECT_ID, $supported);
        $this->assertContains(Query::TRANSACTION_ID, $supported);
        $this->assertContains(Query::LEGACY_TRANSACTION_HASH, $supported);
        $this->assertContains(Query::ROOT, $supported);
        $this->assertContains(Query::USER_ID, $supported);
        $this->assertContains(Query::CREATED_AT, $supported);
        $this->assertContains(Query::ID, $supported);
    }

    public function testUnsupportedFilterThrows(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->newQuery()->addFilter(new SimpleFilter('nonexistent_column', 'value'));
    }

    public function testGetFilters(): void
    {
        $query = $this->newQuery();
        $filter = new SimpleFilter(Query::TYPE, TransactionType::INSERT);
        $query->addFilter($filter);
        $filters = $query->getFilters();
        $this->assertArrayHasKey(Query::TYPE, $filters);
        $this->assertContains($filter, $filters[Query::TYPE]);
    }

    public function testRangeFilter(): void
    {
        $query = $this->newQuery();
        $query->addFilter(new RangeFilter(Query::ID, 1, 3));

        $entries = $query->execute();
        foreach ($entries as $entry) {
            $this->assertGreaterThanOrEqual(1, $entry->id);
            $this->assertLessThanOrEqual(3, $entry->id);
        }
    }

    private function newQuery(): Query
    {
        return new Query(
            'authors_audit',
            Manager::connection(),
            'UTC'
        );
    }
}
