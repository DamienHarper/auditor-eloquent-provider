<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Eloquent\Tests\Persistence\Reader;

use DH\Auditor\Exception\AccessDeniedException;
use DH\Auditor\Exception\InvalidArgumentException;
use DH\Auditor\Model\Entry;
use DH\Auditor\Model\TransactionType;
use DH\Auditor\Provider\Eloquent\Persistence\Reader\Reader;
use DH\Auditor\Provider\Eloquent\Tests\Fixtures\Model\Author;
use DH\Auditor\Provider\Eloquent\Tests\Fixtures\Model\Comment;
use DH\Auditor\Provider\Eloquent\Tests\Fixtures\Model\Post;
use DH\Auditor\Provider\Eloquent\Tests\Fixtures\Model\Tag;
use DH\Auditor\Provider\Eloquent\Tests\Traits\Schema\BlogSchemaSetupTrait;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[Small]
final class ReaderTest extends TestCase
{
    use BlogSchemaSetupTrait;

    public function testReaderCanBeInstantiated(): void
    {
        $this->assertInstanceOf(Reader::class, $this->reader());
        $this->assertSame($this->provider, $this->reader()->getProvider());
    }

    public function testCreateQueryThrowsForNonAuditableEntity(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->reader()->createQuery(\stdClass::class);
    }

    public function testGetEntityTableName(): void
    {
        $this->assertSame('authors', $this->reader()->getEntityTableName(Author::class));
        $this->assertSame('posts', $this->reader()->getEntityTableName(Post::class));
        $this->assertSame('comments', $this->reader()->getEntityTableName(Comment::class));
        $this->assertSame('tags', $this->reader()->getEntityTableName(Tag::class));
    }

    public function testGetEntityAuditTableName(): void
    {
        $this->assertSame('authors_audit', $this->reader()->getEntityAuditTableName(Author::class));
        $this->assertSame('posts_audit', $this->reader()->getEntityAuditTableName(Post::class));
    }

    public function testAuthorAuditContainsInserts(): void
    {
        $entries = $this->reader()->createQuery(Author::class, ['type' => TransactionType::INSERT])->execute();
        $this->assertCount(3, $entries);

        foreach ($entries as $entry) {
            $this->assertInstanceOf(Entry::class, $entry);
            $this->assertSame(TransactionType::INSERT, $entry->type);
        }
    }

    public function testAuthorAuditContainsUpdate(): void
    {
        $entries = $this->reader()->createQuery(Author::class, ['type' => TransactionType::UPDATE])->execute();
        $this->assertCount(1, $entries);
        $this->assertSame(TransactionType::UPDATE, $entries[0]->type);
    }

    public function testAuthorAuditContainsDelete(): void
    {
        $entries = $this->reader()->createQuery(Author::class, ['type' => TransactionType::REMOVE])->execute();
        $this->assertCount(1, $entries);
        $this->assertSame(TransactionType::REMOVE, $entries[0]->type);
    }

    public function testAuthorAuditTotalCount(): void
    {
        $count = $this->reader()->createQuery(Author::class, ['page_size' => null])->count();
        $this->assertSame(5, $count); // 3 inserts + 1 update + 1 delete
    }

    public function testTagAuditContainsOnlyInserts(): void
    {
        $entries = $this->reader()->createQuery(Tag::class, ['page_size' => null])->execute();
        $this->assertCount(5, $entries);

        foreach ($entries as $entry) {
            $this->assertSame(TransactionType::INSERT, $entry->type);
        }
    }

    public function testPostAuditContainsAssociations(): void
    {
        $entries = $this->reader()->createQuery(Post::class, ['type' => TransactionType::ASSOCIATE, 'page_size' => null])->execute();
        $this->assertCount(8, $entries); // 2 + 3 + 3 associations
    }

    public function testPostAuditContainsDissociations(): void
    {
        $entries = $this->reader()->createQuery(Post::class, ['type' => TransactionType::DISSOCIATE, 'page_size' => null])->execute();
        $this->assertCount(2, $entries); // post4 detaches tag4 + tag5
    }

    public function testCommentAuditContainsInsertsAndUpdates(): void
    {
        $insertCount = $this->reader()->createQuery(Comment::class, ['type' => TransactionType::INSERT])->count();
        $updateCount = $this->reader()->createQuery(Comment::class, ['type' => TransactionType::UPDATE])->count();
        $this->assertSame(3, $insertCount);
        $this->assertSame(3, $updateCount);
    }

    public function testFilterByObjectId(): void
    {
        $entries = $this->reader()->createQuery(Author::class, ['object_id' => '1', 'page_size' => null])->execute();
        $this->assertNotEmpty($entries);
        foreach ($entries as $entry) {
            $this->assertSame('1', $entry->objectId);
        }
    }

    public function testLegacyColumnIsLookedUpOncePerTable(): void
    {
        $reader = $this->reader();
        $connection = $this->getDefaultConnection();
        $count = static function (callable $read) use ($connection): int {
            $connection->flushQueryLog();
            $connection->enableQueryLog();
            $read();
            $connection->disableQueryLog();

            return \count($connection->getQueryLog());
        };

        $first = $count(static fn (): array => $reader->getAuditsByTransactionId('01JHZ5V9Q4G6Y6W2M3N4P5Q6R7'));
        $second = $count(static fn (): array => $reader->getAuditsByTransactionId('01JHZ5V9Q4G6Y6W2M3N4P5Q6R7'));

        // one select per audit table, and no more schema lookups
        $this->assertCount($second, $this->provider->getConfiguration()->getEntities());
        $this->assertGreaterThan($second, $first);
    }

    public function testGetAuditsByTransactionIdReturnsGroupedEntries(): void
    {
        // Get a known transaction id from an author insert
        $insertEntries = $this->reader()->createQuery(Author::class, ['type' => TransactionType::INSERT, 'page_size' => null])->execute();
        $this->assertNotEmpty($insertEntries);

        $transactionId = $insertEntries[0]->transactionId;
        $this->assertIsString($transactionId);
        $results = $this->reader()->getAuditsByTransactionId($transactionId);

        // Transaction 1 includes authors, posts, comments, tags — all in the same transaction
        $this->assertNotEmpty($results);
        $this->assertArrayHasKey(Author::class, $results);
        $this->assertArrayHasKey(Post::class, $results);
        foreach ($results as $entity => $entries) {
            foreach ($entries as $entry) {
                $this->assertSame($transactionId, $entry->transactionId);
                $this->assertSame($entity, $entry->entity);
            }
        }
    }

    public function testCreateQueryFiltersByTransactionId(): void
    {
        $insertEntries = $this->reader()->createQuery(Author::class, ['type' => TransactionType::INSERT, 'page_size' => null])->execute();
        $transactionId = $insertEntries[0]->transactionId;

        $entries = $this->reader()->createQuery(Author::class, ['transaction_id' => $transactionId, 'page_size' => null])->execute();
        $this->assertCount(3, $entries);
    }

    public function testBlameInfoIsPopulated(): void
    {
        $entries = $this->reader()->createQuery(Author::class, ['type' => TransactionType::INSERT, 'page_size' => null])->execute();
        $this->assertNotEmpty($entries);

        $entry = $entries[0];
        $this->assertNotNull($entry->userId);
        $this->assertNotNull($entry->username);
        $this->assertNotNull($entry->ip);
    }

    public function testPaginate(): void
    {
        $query = $this->reader()->createQuery(Post::class, ['page_size' => null]);
        $page = $this->reader()->paginate($query, 1, 5);

        $this->assertArrayHasKey('results', $page);
        $this->assertArrayHasKey('numResults', $page);
        $this->assertArrayHasKey('numPages', $page);
        $this->assertArrayHasKey('currentPage', $page);
        $this->assertSame(1, $page['currentPage']);
        $this->assertGreaterThan(0, $page['numResults']);
    }

    public function testPaginateReadsTheRequestedPage(): void
    {
        $all = $this->reader()->createQuery(Post::class, ['page_size' => null])->execute();
        $this->assertGreaterThan(2, \count($all));

        $page = $this->reader()->paginate($this->reader()->createQuery(Post::class), 2, 2);
        $this->assertSame(\count($all), $page['numResults']);
        $this->assertSame(2, $page['currentPage']);
        $this->assertSame(
            \array_map(static fn (Entry $entry): int => $entry->id, \array_slice($all, 2, 2)),
            \array_map(static fn (Entry $entry): int => $entry->id, iterator_to_array($page['results'], false)),
        );
    }

    public function testCountIgnoresThePageOfTheQuery(): void
    {
        $total = $this->reader()->createQuery(Post::class, ['page_size' => null])->count();

        $this->assertSame($total, $this->reader()->createQuery(Post::class, ['page' => 2, 'page_size' => 2])->count());
    }

    #[TestWith([0])]
    #[TestWith([-5])]
    public function testPaginateRefusesANonPositivePageSize(int $pageSize): void
    {
        $query = $this->reader()->createQuery(Post::class);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(\sprintf('The page size must be at least 1, %d given.', $pageSize));

        $this->reader()->paginate($query, 1, $pageSize);
    }

    public function testRoleCheckerDeniesAccess(): void
    {
        $this->provider->getAuditor()->getConfiguration()->setRoleChecker(
            static fn (string $entity, string $scope): bool => false
        );

        $this->expectException(AccessDeniedException::class);
        $this->reader()->createQuery(Author::class);
    }

    private function reader(): Reader
    {
        return new Reader($this->provider);
    }
}
