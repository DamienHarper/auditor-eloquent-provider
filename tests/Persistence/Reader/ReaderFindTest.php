<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Eloquent\Tests\Persistence\Reader;

use DH\Auditor\Exception\AccessDeniedException;
use DH\Auditor\Exception\InvalidArgumentException;
use DH\Auditor\Model\Entry;
use DH\Auditor\Provider\Eloquent\Configuration;
use DH\Auditor\Provider\Eloquent\Persistence\Reader\Reader;
use DH\Auditor\Provider\Eloquent\Persistence\Schema\SchemaManager;
use DH\Auditor\Provider\Eloquent\Tests\Fixtures\Model\Author;
use DH\Auditor\Provider\Eloquent\Tests\Fixtures\Model\Comment;
use DH\Auditor\Provider\Eloquent\Tests\Fixtures\Model\Post;
use DH\Auditor\Provider\Eloquent\Tests\Fixtures\Model\Tag;
use DH\Auditor\Provider\Eloquent\Tests\Traits\Schema\BlogSchemaSetupTrait;
use DH\Auditor\Reader\AuditReaderInterface;
use DH\Auditor\Reader\EntryCriteria;
use DH\Auditor\Reader\EntryPage;
use Illuminate\Database\Capsule\Manager;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;

/**
 * Reader as the provider-agnostic AuditReaderInterface of the core.
 *
 * @internal
 */
#[Small]
final class ReaderFindTest extends TestCase
{
    use BlogSchemaSetupTrait;

    private const array ENTITIES = [Author::class, Comment::class, Post::class, Tag::class];

    public function testImplementsTheCoreContract(): void
    {
        $this->assertInstanceOf(AuditReaderInterface::class, new Reader($this->provider));
    }

    public function testReadableEntities(): void
    {
        $reader = new Reader($this->provider);
        $expected = self::ENTITIES;
        sort($expected);

        $this->assertSame($expected, $reader->getReadableEntities());

        $this->provider->getAuditor()->getConfiguration()->setRoleChecker(static fn (string $entity): bool => Post::class !== $entity);
        $this->assertNotContains(Post::class, $reader->getReadableEntities());
        $this->assertCount(3, $reader->getReadableEntities());
    }

    public function testFindReadsEveryEntityPageAfterPage(): void
    {
        $reader = new Reader($this->provider);
        $total = 0;
        foreach (self::ENTITIES as $entity) {
            $total += $reader->createQuery($entity, ['page_size' => null])->count();
        }

        foreach ([1, 3, 1_000] as $limit) {
            $read = $this->readAll($reader, new EntryCriteria(), $limit);
            $this->assertCount($total, $read, \sprintf('Pages of %d entries.', $limit));
            $this->assertCount($total, array_unique(\array_map(static fn (Entry $entry): string => $entry->entity.'#'.$entry->id, $read)), 'No entry is read twice.');

            $keys = \array_map(static fn (Entry $entry): string => $entry->getSortKey(), $read);
            $sorted = $keys;
            rsort($sorted);
            $this->assertSame($sorted, $keys, 'Most recent first.');
        }
    }

    public function testPagesKeepTransactionsWhole(): void
    {
        $reader = new Reader($this->provider);
        $page = $reader->find(new EntryCriteria(), 1);

        $this->assertTrue($page->hasMore());
        $last = $page->entries[\count($page->entries) - 1];
        $next = $reader->find(new EntryCriteria(), 1, $page->nextCursor);
        $this->assertNotSame($last->transactionId, $next->entries[0]->transactionId, 'The next page starts with another transaction.');
    }

    public function testObjectHistory(): void
    {
        $reader = new Reader($this->provider);
        $expected = \array_map(static fn (Entry $entry): ?int => $entry->id, $reader->createQuery(Post::class, ['object_id' => '1', 'page_size' => null])->execute());

        $page = $reader->find(new EntryCriteria(entities: [Post::class], objectId: '1'), 100);

        $this->assertNotSame([], $expected);
        $this->assertSame($expected, \array_map(static fn (Entry $entry): ?int => $entry->id, $page->entries));
        $this->assertFalse($page->hasMore());
        $this->assertSame([Post::class], array_values(array_unique(\array_map(static fn (Entry $entry): ?string => $entry->entity, $page->entries))));
    }

    public function testTypesAndTransaction(): void
    {
        $reader = new Reader($this->provider);

        $inserts = $this->readAll($reader, new EntryCriteria(types: ['insert']), 100);
        $this->assertNotSame([], $inserts);
        $this->assertSame(['insert'], array_values(array_unique(\array_map(static fn (Entry $entry): string => $entry->type, $inserts))));

        $transactionId = $inserts[0]->transactionId;
        $this->assertIsString($transactionId);
        $expected = 0;
        foreach ($reader->getAuditsByTransactionId($transactionId) as $entries) {
            $expected += \count($entries);
        }

        $page = $reader->find(new EntryCriteria(transactionId: $transactionId), 1_000);
        $this->assertCount($expected, $page->entries);
        $this->assertSame([$transactionId], array_values(array_unique(\array_map(static fn (Entry $entry): ?string => $entry->transactionId, $page->entries))));
    }

    public function testBlameIdsAndChangedFields(): void
    {
        $reader = new Reader($this->provider);
        $all = \count($this->readAll($reader, new EntryCriteria(entities: [Author::class]), 1_000));

        // the test user provider blames user 1 or 2 at random: each entry is read under one of them
        $byUser = 0;
        foreach ([1, 2] as $blameId) {
            $read = $this->readAll($reader, new EntryCriteria(entities: [Author::class], blameIds: [$blameId]), 1_000);
            $this->assertSame(array_fill(0, \count($read), (string) $blameId), \array_map(static fn (Entry $entry): string => (string) $entry->userId, $read));
            $byUser += \count($read);
        }

        $this->assertSame($all, $byUser);

        $expected = $reader->createQuery(Author::class, ['changed_field' => 'fullname', 'page_size' => null])->count();
        $this->assertGreaterThan(0, $expected);
        $this->assertLessThan($all, $expected);
        $this->assertCount($expected, $this->readAll($reader, new EntryCriteria(entities: [Author::class], changedFields: ['fullname']), 1_000));
    }

    public function testDates(): void
    {
        $reader = new Reader($this->provider);
        $all = \count($this->readAll($reader, new EntryCriteria(), 1_000));

        $this->assertCount($all, $this->readAll($reader, new EntryCriteria(since: new \DateTimeImmutable('-1 day')), 1_000));
        $this->assertTrue($reader->find(new EntryCriteria(until: new \DateTimeImmutable('-1 day')), 10)->isEmpty());
        $this->assertTrue($reader->find(new EntryCriteria(since: new \DateTimeImmutable('+1 day')), 10)->isEmpty());
        $this->assertCount($all, $this->readAll($reader, new EntryCriteria(since: new \DateTimeImmutable('-1 day', new \DateTimeZone('Pacific/Kiritimati')), until: new \DateTimeImmutable('+1 day')), 1_000));
    }

    public function testDatesToTheMicrosecond(): void
    {
        $reader = new Reader($this->provider);
        $entry = $reader->find(new EntryCriteria(entities: [Post::class]), 1)->entries[0];
        $createdAt = $entry->createdAt;
        $this->assertInstanceOf(\DateTimeImmutable::class, $createdAt);

        // the stored date, to the microsecond where the platform keeps them (SQLite), to the second otherwise
        $page = $reader->find(new EntryCriteria(entities: [Post::class], since: $createdAt, until: $createdAt->modify('+1 microsecond')), 100);
        $this->assertContains($entry->id, \array_map(static fn (Entry $read): ?int => $read->id, $page->entries), 'A range inside one second.');

        $later = $reader->find(new EntryCriteria(entities: [Post::class], since: $createdAt->modify('+1 microsecond')), 100);
        $this->assertNotContains($entry->id, \array_map(static fn (Entry $read): ?int => $read->id, $later->entries), 'An entry created before "since", in the same second.');
    }

    public function testAnEntityNamedTwiceIsReadOnce(): void
    {
        $reader = new Reader($this->provider);
        $once = $this->readAll($reader, new EntryCriteria(entities: [Post::class]), 1_000);

        $this->assertNotSame([], $once);
        $this->assertCount(\count($once), $this->readAll($reader, new EntryCriteria(entities: [Post::class, Post::class]), 1_000));
        $this->assertCount(
            \count($this->readAll($reader, new EntryCriteria(entities: [Post::class], objectId: '1'), 1_000)),
            $this->readAll($reader, new EntryCriteria(entities: [Post::class, Post::class], objectId: '1'), 1_000),
        );
    }

    public function testUpgradedLegacyTables(): void
    {
        $reader = new Reader($this->provider);
        $all = \count($this->readAll($reader, new EntryCriteria(), 1_000));
        [$transactionId, $expected] = $this->aTransactionOf($reader, Post::class);
        $query = $reader->createQuery(Post::class);

        // entries written before schema v2 in an upgraded table: transaction_id NULL, their id in transaction_hash
        $query->getConnection()->statement(\sprintf('ALTER TABLE %s ADD transaction_hash VARCHAR(40) NULL', $query->getTable()));
        $query->getConnection()->statement(\sprintf('UPDATE %s SET transaction_hash = transaction_id, transaction_id = NULL WHERE transaction_id = ?', $query->getTable()), [$transactionId]);

        $this->assertCount($expected, $reader->find(new EntryCriteria(entities: [Post::class], transactionId: $transactionId), 1_000)->entries);
        $this->assertCount($all, $this->readAll($reader, new EntryCriteria(), 1_000));
    }

    /**
     * An entry without transaction id among the entries of a transaction, at the same date: PostgreSQL sorts a null
     * first in descending order, the cursors compare it as an empty string.
     */
    public function testAnEntryWithoutTransactionIdInTheMiddleOfAPage(): void
    {
        $reader = new Reader($this->provider);
        $query = $reader->createQuery(Post::class);
        $all = $this->readAll($reader, new EntryCriteria(entities: [Post::class]), 1_000);
        $id = null;
        foreach ($all as $entry) {
            if (\count(array_filter($all, static fn (Entry $other): bool => $other->transactionId === $entry->transactionId)) > 1) {
                $id = $entry->id;

                break;
            }
        }

        $this->assertNotNull($id, 'A transaction with several entries.');
        $query->getConnection()->statement(\sprintf('UPDATE %s SET transaction_id = NULL WHERE id = ?', $query->getTable()), [$id]);

        $ids = static fn (array $entries): array => \array_map(static fn (Entry $entry): ?int => $entry->id, $entries);
        $expected = $ids($all);
        sort($expected);
        foreach ([1, 2] as $limit) {
            $read = $ids($this->readAll($reader, new EntryCriteria(entities: [Post::class]), $limit));
            sort($read);
            $this->assertSame($expected, $read, \sprintf('Pages of %d entries.', $limit));
        }
    }

    public function testLegacyTablesNotUpgradedAreRefused(): void
    {
        $reader = new Reader($this->provider);
        $query = $reader->createQuery(Post::class);
        $query->getConnection()->statement(\sprintf('ALTER TABLE %s RENAME COLUMN transaction_id TO transaction_hash', $query->getTable()));

        foreach ([new EntryCriteria(), new EntryCriteria(entities: [Post::class]), new EntryCriteria(rootClass: Post::class, rootId: '1')] as $criteria) {
            try {
                $reader->find($criteria);
                $this->fail('A legacy table not upgraded to schema v2 is refused.');
            } catch (InvalidArgumentException $exception) {
                $this->assertStringContainsString('updateAuditSchema()', $exception->getMessage());
            }
        }

        $this->assertNotSame([], $reader->find(new EntryCriteria(entities: [Author::class]))->entries, 'The other tables are still read.');
        $this->assertNotSame([], $reader->find(new EntryCriteria(rootClass: Author::class, rootId: '1'))->entries, 'The history of another root does not read the table (no roots).');

        // root paths leave the root's own table out
        $configuration = $this->provider->getConfiguration();
        $this->assertInstanceOf(Configuration::class, $configuration);
        $entities = $configuration->getEntities();
        $entities[Comment::class]['roots'] = ['post'];
        $configuration->setEntities($entities);
        new SchemaManager($this->provider)->createRootIndexTable($this->provider->getStorageServiceForEntity(Comment::class));
        $this->assertSame([], $reader->find(new EntryCriteria(rootClass: Post::class, rootId: '1', rootPaths: ['post']))->entries, 'Root paths leave the table of the root out.');
    }

    /**
     * Entries written before schema v2 in upgraded tables, in the same second: each transaction is read whole, by its
     * transaction_hash, as Entry::fromArray() reads it.
     */
    public function testLegacyEntriesOfUpgradedTablesKeepTheirTransactionsWhole(): void
    {
        $reader = new Reader($this->provider);
        foreach ([Post::class, Comment::class] as $entity) {
            $table = $reader->createQuery($entity)->getTable();
            Manager::connection()->statement(\sprintf('ALTER TABLE %s ADD transaction_hash VARCHAR(40) NULL', $table));
            // the most recent transaction first: the ids do not give the order of the transactions
            foreach (['hash-2', 'hash-1'] as $hash) {
                Manager::table($table)->insert(['schema_version' => 1, 'type' => 'update', 'object_id' => '1', 'diffs' => '{}', 'transaction_hash' => $hash, 'created_at' => '2030-01-01 00:00:00']);
            }
        }

        $criteria = new EntryCriteria(entities: [Post::class, Comment::class], since: new \DateTimeImmutable('2030-01-01 00:00:00', new \DateTimeZone('UTC')));
        $this->assertSame(['hash-2', 'hash-2', 'hash-1', 'hash-1'], \array_map(static fn (Entry $entry): ?string => $entry->transactionId, $this->readAll($reader, $criteria, 1)));

        $page = $reader->find($criteria, 1);
        $this->assertCount(2, $page->entries, 'A page keeps the transaction of its last entry whole.');
        $this->assertSame(['hash-1', 'hash-1'], \array_map(static fn (Entry $entry): ?string => $entry->transactionId, $reader->find($criteria, 1, $page->nextCursor)->entries));
    }

    public function testEntitiesTheUserCannotReadAreSkipped(): void
    {
        $reader = new Reader($this->provider);
        $this->provider->getAuditor()->getConfiguration()->setRoleChecker(static fn (string $entity): bool => Post::class !== $entity);

        $read = $this->readAll($reader, new EntryCriteria(), 1_000);
        $this->assertNotSame([], $read);
        $this->assertNotContains(Post::class, \array_map(static fn (Entry $entry): ?string => $entry->entity, $read));

        $this->expectException(AccessDeniedException::class);
        $reader->find(new EntryCriteria(entities: [Post::class]));
    }

    public function testUnknownEntity(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('is not audited');

        new Reader($this->provider)->find(new EntryCriteria(entities: ['App\Unknown']));
    }

    public function testInvalidCursor(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new Reader($this->provider)->find(new EntryCriteria(), 10, 'not-a-cursor');
    }

    public function testInvalidLimit(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The page size must be at least 1.');

        new Reader($this->provider)->find(new EntryCriteria(), 0);
    }

    /**
     * @param class-string $entity
     *
     * @return array{string, int} the transaction id of the last entry of $entity, and its number of entries in the
     *                            audit table of $entity
     */
    private function aTransactionOf(Reader $reader, string $entity): array
    {
        $transactionId = $reader->find(new EntryCriteria(entities: [$entity]), 1)->entries[0]->transactionId;
        $this->assertIsString($transactionId);
        $expected = \count($reader->find(new EntryCriteria(entities: [$entity], transactionId: $transactionId), 1_000)->entries);
        $this->assertGreaterThan(0, $expected);

        return [$transactionId, $expected];
    }

    /**
     * @return list<Entry>
     */
    private function readAll(Reader $reader, EntryCriteria $criteria, int $limit): array
    {
        $read = [];
        $after = null;
        do {
            $page = $reader->find($criteria, $limit, $after);
            $this->assertInstanceOf(EntryPage::class, $page);
            array_push($read, ...$page->entries);
            $after = $page->nextCursor;
        } while ($page->hasMore());

        return $read;
    }
}
