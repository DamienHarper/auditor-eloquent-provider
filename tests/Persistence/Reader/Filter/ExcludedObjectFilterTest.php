<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Eloquent\Tests\Persistence\Reader\Filter;

use DH\Auditor\Provider\Eloquent\Persistence\Reader\Filter\ExcludedObjectFilter;
use DH\Auditor\Provider\Eloquent\Persistence\Reader\Query;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;

/**
 * The history of a root whose root is indexed under itself is covered by RootIndexTest.
 *
 * @internal
 */
#[Small]
final class ExcludedObjectFilterTest extends TestCase
{
    public function testSql(): void
    {
        $filter = new ExcludedObjectFilter('42');

        $this->assertSame(Query::OBJECT_ID, $filter->getName());
        $this->assertSame(['sql' => 'object_id <> :excluded_object_id', 'params' => ['excluded_object_id' => '42']], $filter->getSQL());
    }
}
