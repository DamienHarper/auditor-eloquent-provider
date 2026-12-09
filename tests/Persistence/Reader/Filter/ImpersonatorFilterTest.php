<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Eloquent\Tests\Persistence\Reader\Filter;

use DH\Auditor\Exception\InvalidArgumentException;
use DH\Auditor\Model\Entry;
use DH\Auditor\Provider\Eloquent\Persistence\Reader\Filter\ImpersonatorFilter;
use DH\Auditor\Provider\Eloquent\Persistence\Reader\Query;
use DH\Auditor\Provider\Eloquent\Persistence\Reader\Reader;
use DH\Auditor\Provider\Eloquent\Tests\Fixtures\Model\Author;
use DH\Auditor\Provider\Eloquent\Tests\Traits\Schema\BlogSchemaSetupTrait;
use DH\Auditor\User\User;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[Small]
final class ImpersonatorFilterTest extends TestCase
{
    use BlogSchemaSetupTrait;

    public function testAnyImpersonator(): void
    {
        $filter = new ImpersonatorFilter();

        $this->assertSame(Query::BLAME, $filter->getName());
        $this->assertNull($filter->getImpersonatorId());
    }

    public function testImpersonatorId(): void
    {
        $this->assertSame('1', new ImpersonatorFilter('1')->getImpersonatorId());
    }

    public function testEmptyImpersonatorId(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new ImpersonatorFilter('');
    }

    public function testGetSqlNeedsTheQuery(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new ImpersonatorFilter()->getSQL();
    }

    public function testKeepsTheEntriesOfImpersonators(): void
    {
        $configuration = $this->provider->getAuditor()->getConfiguration();
        $configuration->setUserProvider(static fn (): User => new User('1', 'dark.vador', null, new User('9', 'admin')));
        $byAdmin = Author::create(['fullname' => 'By admin', 'email' => 'admin@example.com']);
        $configuration->setUserProvider(static fn (): User => new User('1', 'dark.vador', null, new User('8', 'support')));
        $bySupport = Author::create(['fullname' => 'By support', 'email' => 'support@example.com']);

        $reader = new Reader($this->provider);
        $this->assertSame([(string) $bySupport->id, (string) $byAdmin->id], $this->objectIds($reader->createQuery(Author::class, ['page_size' => null])->addFilter(new ImpersonatorFilter())->execute()));
        $this->assertSame([(string) $byAdmin->id], $this->objectIds($reader->createQuery(Author::class, ['page_size' => null])->addFilter(new ImpersonatorFilter('9'))->execute()));
        $this->assertSame([], $reader->createQuery(Author::class, ['page_size' => null])->addFilter(new ImpersonatorFilter('7'))->execute());

        // several filters of a query keep their own value
        $query = $reader->createQuery(Author::class, ['page_size' => null])->addFilter(new ImpersonatorFilter('9'))->addFilter(new ImpersonatorFilter('8'));
        $this->assertSame([], $query->execute());
    }

    /**
     * @param array<Entry> $entries
     *
     * @return list<string>
     */
    private function objectIds(array $entries): array
    {
        return array_map(static fn (Entry $entry): string => (string) $entry->objectId, $entries);
    }
}
