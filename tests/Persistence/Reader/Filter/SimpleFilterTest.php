<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Eloquent\Tests\Persistence\Reader\Filter;

use DH\Auditor\Provider\Eloquent\Persistence\Reader\Filter\SimpleFilter;
use DH\Auditor\Provider\Eloquent\Persistence\Reader\Query;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[Small]
final class SimpleFilterTest extends TestCase
{
    public function testSingleValueProducesEquality(): void
    {
        $filter = new SimpleFilter(Query::TYPE, 'insert');
        $this->assertSame(Query::TYPE, $filter->getName());

        $sql = $filter->getSQL();
        $this->assertStringContainsString('type', $sql['sql']);
        $this->assertStringContainsString('=', $sql['sql']);
        $this->assertSame(['insert'], array_values($sql['params']));
    }

    public function testMultipleValuesProducesIn(): void
    {
        $filter = new SimpleFilter(Query::TYPE, ['insert', 'update']);
        $sql = $filter->getSQL();
        $this->assertStringContainsString('IN', $sql['sql']);
        $this->assertCount(2, array_values($sql['params'])[0]);
    }

    public function testGetValue(): void
    {
        $filter = new SimpleFilter(Query::OBJECT_ID, '42');
        $this->assertSame('42', $filter->getValue());
    }
}
