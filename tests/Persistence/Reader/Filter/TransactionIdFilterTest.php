<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Eloquent\Tests\Persistence\Reader\Filter;

use DH\Auditor\Exception\InvalidArgumentException;
use DH\Auditor\Provider\Eloquent\Persistence\Reader\Filter\TransactionIdFilter;
use DH\Auditor\Provider\Eloquent\Persistence\Reader\Query;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;

/**
 * The schemas of the audit tables (upgraded, legacy) are covered by
 * ReaderFindTest::testLegacyTablesNotUpgradedAreRefused() and testUpgradedLegacyTables().
 *
 * @internal
 */
#[Small]
final class TransactionIdFilterTest extends TestCase
{
    public function testName(): void
    {
        $this->assertSame(Query::TRANSACTION_ID, new TransactionIdFilter('01JTRANSACTION')->getName());
    }

    public function testNeedsTheQuery(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new TransactionIdFilter('01JTRANSACTION')->getSQL();
    }
}
