<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Eloquent\Tests\Persistence\Reader\Filter;

use DH\Auditor\Provider\Eloquent\Persistence\Reader\Filter\NullFilter;
use DH\Auditor\Provider\Eloquent\Persistence\Reader\Query;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[Small]
final class NullFilterTest extends TestCase
{
    public function testProducesIsNullSql(): void
    {
        $filter = new NullFilter(Query::USER_ID);
        $sql = $filter->getSQL();
        $this->assertStringContainsString('IS NULL', $sql['sql']);
        $this->assertStringContainsString('blame_id', $sql['sql']);
        $this->assertSame([], $sql['params']);
    }

    public function testGetName(): void
    {
        $filter = new NullFilter(Query::DISCRIMINATOR);
        $this->assertSame(Query::DISCRIMINATOR, $filter->getName());
    }
}
