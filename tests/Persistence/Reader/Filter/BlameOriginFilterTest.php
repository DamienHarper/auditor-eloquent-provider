<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Eloquent\Tests\Persistence\Reader\Filter;

use DH\Auditor\Blame\BlameContext;
use DH\Auditor\Exception\InvalidArgumentException;
use DH\Auditor\History\BlameOrigin;
use DH\Auditor\Model\Entry;
use DH\Auditor\Provider\Eloquent\Persistence\Reader\Filter\BlameOriginFilter;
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
final class BlameOriginFilterTest extends TestCase
{
    use BlogSchemaSetupTrait;

    public function testOrigins(): void
    {
        $filter = new BlameOriginFilter(['console', BlameOrigin::Console, BlameOrigin::Http]);

        $this->assertSame(Query::BLAME, $filter->getName());
        $this->assertSame([BlameOrigin::Console, BlameOrigin::Http], $filter->getOrigins());
    }

    public function testInvalidOrigin(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid blame origin "cli"');

        new BlameOriginFilter('cli');
    }

    public function testNoOrigin(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new BlameOriginFilter([]);
    }

    public function testGetSqlNeedsTheQuery(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new BlameOriginFilter('http')->getSQL();
    }

    /**
     * The SQL predicate must select exactly the entries BlameOrigin::fromEntry() tells of the origins.
     */
    public function testKeepsTheEntriesOfTheOrigins(): void
    {
        // the fixtures are made in web requests (a firewall); then a command, a message handler, the system
        $stack = $this->provider->getAuditor()->getConfiguration()->getBlameContextStack();
        $stack->run(new BlameContext(BlameOrigin::CONSOLE_CONTEXT, 'app:import'), static fn (): Author => Author::create(['fullname' => 'Console', 'email' => 'console@example.com']));
        $stack->run(new BlameContext(BlameOrigin::MESSENGER_CONTEXT, 'ImportMessage'), static fn (): Author => Author::create(['fullname' => 'Messenger', 'email' => 'messenger@example.com']));
        $stack->run(new BlameContext('import', 'Batch #1'), static fn (): Author => Author::create(['fullname' => 'Other context', 'email' => 'other@example.com']));
        $this->provider->getAuditor()->getConfiguration()->setSecurityProvider(static fn (): array => [null, null]);
        Author::create(['fullname' => 'System', 'email' => 'system@example.com']);
        // an empty firewall is no firewall
        $this->provider->getAuditor()->getConfiguration()->setSecurityProvider(static fn (): array => ['1.2.3.4', '']);
        Author::create(['fullname' => 'Empty firewall', 'email' => 'empty@example.com']);

        $reader = new Reader($this->provider);
        $entries = $reader->createQuery(Author::class, ['page_size' => null])->execute();
        foreach ([[BlameOrigin::Http], [BlameOrigin::Console], [BlameOrigin::Messenger], [BlameOrigin::System], [BlameOrigin::Console, BlameOrigin::Messenger]] as $origins) {
            $expected = array_values(array_filter($entries, static fn (Entry $entry): bool => \in_array(BlameOrigin::fromEntry($entry), $origins, true)));
            $this->assertNotSame([], $expected);
            $this->assertSame(
                $this->ids($expected),
                $this->ids($reader->createQuery(Author::class, ['blame_origin' => $origins, 'page_size' => null])->execute()),
                implode(', ', array_map(static fn (BlameOrigin $origin): string => $origin->value, $origins)),
            );
        }
    }

    /**
     * @param array<Entry> $entries
     *
     * @return list<int>
     */
    private function ids(array $entries): array
    {
        return array_map(static fn (Entry $entry): int => (int) $entry->id, $entries);
    }
}
