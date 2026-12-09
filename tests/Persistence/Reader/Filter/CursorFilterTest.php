<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Eloquent\Tests\Persistence\Reader\Filter;

use DH\Auditor\Exception\InvalidArgumentException;
use DH\Auditor\Provider\Eloquent\Persistence\Reader\Filter\CursorFilter;
use DH\Auditor\Provider\Eloquent\Persistence\Reader\Query;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[Small]
final class CursorFilterTest extends TestCase
{
    public function testBefore(): void
    {
        $filter = new CursorFilter('2026-11-23 10:00:00', '01TX', CursorFilter::TIE_ID, 42);

        $this->assertSame(Query::CURSOR, $filter->getName());
        $this->assertSame([
            'sql' => "(created_at < :cursor_before_date OR (created_at = :cursor_before_date AND (COALESCE(transaction_id, '') < :cursor_before_tx OR (COALESCE(transaction_id, '') = :cursor_before_tx AND id < :cursor_before_id))))",
            'params' => ['cursor_before_date' => '2026-11-23 10:00:00', 'cursor_before_tx' => '01TX', 'cursor_before_id' => 42],
        ], $filter->getSQL());
    }

    public function testAfter(): void
    {
        $all = new CursorFilter('2026-11-23 10:00:00', '01TX', CursorFilter::TIE_ALL, before: false)->getSQL();
        $none = new CursorFilter('2026-11-23 10:00:00', '01TX', CursorFilter::TIE_NONE, before: false)->getSQL();

        $this->assertStringContainsString('created_at > :cursor_after_date', (string) $all['sql']);
        $this->assertStringContainsString('= :cursor_after_tx AND 1 = 1)', (string) $all['sql']);
        $this->assertStringContainsString('= :cursor_after_tx AND 1 = 0)', (string) $none['sql']);
        $this->assertArrayNotHasKey('cursor_after_id', $all['params']);
    }

    public function testInvalidTieMode(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new CursorFilter('2026-11-23 10:00:00', '01TX', 'some');
    }
}
