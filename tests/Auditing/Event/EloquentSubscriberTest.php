<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Eloquent\Tests\Auditing\Event;

use DH\Auditor\Event\LifecycleEvent;
use DH\Auditor\Model\Entry;
use DH\Auditor\Model\TransactionType;
use DH\Auditor\Provider\Eloquent\Persistence\Reader\Reader;
use DH\Auditor\Provider\Eloquent\Tests\Fixtures\Model\Author;
use DH\Auditor\Provider\Eloquent\Tests\Fixtures\Model\Post;
use DH\Auditor\Provider\Eloquent\Tests\Fixtures\Model\Tag;
use DH\Auditor\Provider\Eloquent\Tests\Traits\Schema\BlogSchemaSetupTrait;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Events\TransactionCommitting;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[Small]
final class EloquentSubscriberTest extends TestCase
{
    use BlogSchemaSetupTrait;

    /**
     * Verify that the subscriber is registered and processes events by checking
     * that seed operations produced audit entries (integration smoke test).
     */
    public function testSubscriberRegistersAndProcessesEvents(): void
    {
        // If subscriber is not registered, no audit entries would exist
        $count = $this->reader()->createQuery(Author::class, ['page_size' => null])->count();
        $this->assertGreaterThan(0, $count);
    }

    /**
     * Non-audited models must not produce audit entries.
     * Tag is audited; if we create a model not in the provider's entity list it should be ignored.
     */
    public function testNonAuditedModelIsIgnored(): void
    {
        $entities = $this->provider->getConfiguration()->getEntities();

        // Capture count while Tag is still audited
        $countBefore = $this->reader()->createQuery(Tag::class, ['type' => TransactionType::INSERT, 'page_size' => null])->count();

        // Temporarily remove Tag from audited entities
        $this->provider->getConfiguration()->setEntities(
            array_filter($entities, static fn (string $k): bool => Tag::class !== $k, ARRAY_FILTER_USE_KEY)
        );

        // Insert a tag — should NOT be audited
        $this->getDefaultConnection()->transaction(static function (): void {
            $tag = new Tag();
            $tag->title = 'unaudited-tag';
            $tag->save();
        });

        // Restore entities before querying
        $this->provider->getConfiguration()->setEntities($entities);

        $countAfter = $this->reader()->createQuery(Tag::class, ['type' => TransactionType::INSERT, 'page_size' => null])->count();

        $this->assertSame($countBefore, $countAfter);
    }

    /**
     * A DB transaction rollback must discard any buffered audit entries.
     */
    public function testRollbackDiscardsBufferedEntries(): void
    {
        $countBefore = $this->reader()->createQuery(Author::class, ['type' => TransactionType::INSERT, 'page_size' => null])->count();

        try {
            $this->getDefaultConnection()->transaction(static function (): never {
                $author = new Author();
                $author->fullname = 'Rollback Author';
                $author->email = 'rollback@test.com';
                $author->save();

                throw new \RuntimeException('trigger rollback');
            });
        } catch (\RuntimeException) {
            // Expected
        }

        $countAfter = $this->reader()->createQuery(Author::class, ['type' => TransactionType::INSERT, 'page_size' => null])->count();

        $this->assertSame($countBefore, $countAfter);
    }

    /**
     * In auto-commit mode (no explicit transaction wrapper), an audit entry must be
     * flushed immediately after the model event fires.
     */
    public function testAutoCommitModeFlushesImmediately(): void
    {
        $countBefore = $this->reader()->createQuery(Author::class, ['type' => TransactionType::INSERT, 'page_size' => null])->count();

        // No transaction wrapper — pure auto-commit
        $author = new Author();
        $author->fullname = 'AutoCommit Author';
        $author->email = 'autocommit@test.com';
        $author->save();

        $countAfter = $this->reader()->createQuery(Author::class, ['type' => TransactionType::INSERT, 'page_size' => null])->count();

        $this->assertSame($countBefore + 1, $countAfter);
    }

    /**
     * Insert inside an explicit transaction must only be committed once the transaction commits.
     */
    public function testInsideExplicitTransactionFlushedOnCommit(): void
    {
        $countBefore = $this->reader()->createQuery(Author::class, ['type' => TransactionType::INSERT, 'page_size' => null])->count();

        $this->getDefaultConnection()->transaction(static function (): void {
            $author = new Author();
            $author->fullname = 'TxAuthor';
            $author->email = 'txauthor@test.com';
            $author->save();
        });

        $countAfter = $this->reader()->createQuery(Author::class, ['type' => TransactionType::INSERT, 'page_size' => null])->count();
        $this->assertSame($countBefore + 1, $countAfter);
    }

    /**
     * Updating a model inside a transaction must produce an UPDATE audit entry.
     */
    public function testUpdateInsideTransactionProducesEntry(): void
    {
        $countBefore = $this->reader()->createQuery(Author::class, ['type' => TransactionType::UPDATE, 'page_size' => null])->count();

        // Fetch first author (already exists from seed)
        $author = Author::first();
        $this->assertNotNull($author);

        $this->getDefaultConnection()->transaction(static function () use ($author): void {
            $author->fullname = 'Updated In Subscriber Test';
            $author->save();
        });

        $countAfter = $this->reader()->createQuery(Author::class, ['type' => TransactionType::UPDATE, 'page_size' => null])->count();
        $this->assertSame($countBefore + 1, $countAfter);
    }

    /**
     * Deleting a model inside a transaction must produce a REMOVE audit entry.
     */
    public function testDeleteInsideTransactionProducesEntry(): void
    {
        // Insert a disposable author first (auto-commit)
        $author = new Author();
        $author->fullname = 'ToDelete';
        $author->email = 'todelete@test.com';
        $author->save();

        $countBefore = $this->reader()->createQuery(Author::class, ['type' => TransactionType::REMOVE, 'page_size' => null])->count();

        $this->getDefaultConnection()->transaction(static function () use ($author): void {
            $author->forceDelete();
        });

        $countAfter = $this->reader()->createQuery(Author::class, ['type' => TransactionType::REMOVE, 'page_size' => null])->count();
        $this->assertSame($countBefore + 1, $countAfter);
    }

    /**
     * Soft-deleting a Post (which uses SoftDeletes) must set soft_delete = true in extra_data.
     */
    public function testSoftDeleteSetsExtraDataFlag(): void
    {
        $post = Post::first();
        $this->assertNotNull($post);

        $postId = (string) $post->getKey();

        $this->getDefaultConnection()->transaction(static function () use ($post): void {
            $post->delete();
        });

        $entries = $this->reader()->createQuery(Post::class, [
            'type' => TransactionType::REMOVE,
            'object_id' => $postId,
            'page_size' => null,
        ])->execute();

        $this->assertNotEmpty($entries);
        $extra = $entries[0]->extraData;
        $this->assertNotNull($extra);
        $this->assertTrue($extra['soft_delete']);
        // without "full_snapshot_on_remove", a removal records the summary of the model only
        $this->assertSame([], $entries[0]->getDiffs());
        $this->assertSame((int) $postId, $entries[0]->getDiffSource()['id']);
    }

    /**
     * Pivot attach must produce an ASSOCIATE audit entry; pivot detach must produce DISSOCIATE.
     */
    public function testPivotAttachProducesAssociateEntry(): void
    {
        $post = Post::first();
        $this->assertNotNull($post);

        $tag = new Tag();
        $tag->title = 'subscriber-test-tag';
        $tag->save();

        $countBefore = $this->reader()->createQuery(Post::class, [
            'type' => TransactionType::ASSOCIATE,
            'page_size' => null,
        ])->count();

        $this->getDefaultConnection()->transaction(static function () use ($post, $tag): void {
            $post->tags()->attach($tag->id);
        });

        $countAfter = $this->reader()->createQuery(Post::class, [
            'type' => TransactionType::ASSOCIATE,
            'page_size' => null,
        ])->count();

        $this->assertSame($countBefore + 1, $countAfter);
    }

    public function testPivotDetachProducesDissociateEntry(): void
    {
        $post = Post::first();
        $this->assertNotNull($post);

        // Attach first (auto-commit, outside the count window we care about)
        $tag = new Tag();
        $tag->title = 'detach-test-tag';
        $tag->save();
        $post->tags()->attach($tag->id);

        $countBefore = $this->reader()->createQuery(Post::class, [
            'type' => TransactionType::DISSOCIATE,
            'page_size' => null,
        ])->count();

        $this->getDefaultConnection()->transaction(static function () use ($post, $tag): void {
            $post->tags()->detach($tag->id);
        });

        $countAfter = $this->reader()->createQuery(Post::class, [
            'type' => TransactionType::DISSOCIATE,
            'page_size' => null,
        ])->count();

        $this->assertSame($countBefore + 1, $countAfter);
    }

    public function testNestedCommitWritesNothingBeforeTheOuterCommit(): void
    {
        $connection = $this->getDefaultConnection();
        $countBefore = $this->authorInsertions();
        $countInside = null;

        $connection->transaction(function () use ($connection, &$countInside): void {
            $this->createAuthor('Outer');
            $connection->transaction(fn (): Author => $this->createAuthor('Inner'));
            $countInside = $this->authorInsertions();
        });

        $this->assertSame($countBefore, $countInside);
        $this->assertSame($countBefore + 2, $this->authorInsertions());
    }

    public function testRolledBackNestedTransactionIsForgotten(): void
    {
        $connection = $this->getDefaultConnection();
        $removals = $this->countEntries(Author::class, TransactionType::REMOVE);
        $associations = $this->countEntries(Post::class, TransactionType::ASSOCIATE);

        $connection->transaction(function () use ($connection): void {
            $outer = $this->createAuthor('Kept before');
            $outer->fullname = 'Kept before, updated';
            $outer->save();

            try {
                $connection->transaction(function (): never {
                    $inner = $this->createAuthor('Rolled back');
                    $inner->fullname = 'Rolled back, updated';
                    $inner->save();
                    $inner->delete();
                    Post::findOrFail(1)->tags()->attach(Tag::firstOrFail()->id);

                    throw new \RuntimeException('rollback');
                });
            } catch (\RuntimeException) {
            }

            $this->createAuthor('Kept after');
        });

        $names = $this->authorNames();
        $this->assertContains('Kept before', $names);
        $this->assertContains('Kept before, updated', $names);
        $this->assertContains('Kept after', $names);
        $this->assertNotContains('Rolled back', $names);
        $this->assertNotContains('Rolled back, updated', $names);
        $this->assertSame($removals, $this->countEntries(Author::class, TransactionType::REMOVE));
        $this->assertSame($associations, $this->countEntries(Post::class, TransactionType::ASSOCIATE));
    }

    public function testNestedTransactionRolledBackBeforeAnyOtherChange(): void
    {
        $connection = $this->getDefaultConnection();

        $connection->transaction(function () use ($connection): void {
            try {
                $connection->transaction(function (): never {
                    $this->createAuthor('Rolled back');

                    throw new \RuntimeException('rollback');
                });
            } catch (\RuntimeException) {
            }

            $this->createAuthor('Kept after');
        });

        $names = $this->authorNames();
        $this->assertContains('Kept after', $names);
        $this->assertNotContains('Rolled back', $names);
    }

    /**
     * A savepoint created while the subscriber did not listen is unknown: rather than losing the changes of the outer
     * transaction, the changes are kept.
     */
    #[TestWith([true])]
    #[TestWith([false])]
    public function testRollbackToAnUnknownSavepointKeepsTheChanges(bool $release): void
    {
        $connection = $this->getDefaultConnection();
        $dispatcher = $connection->getEventDispatcher();
        $this->assertInstanceOf(Dispatcher::class, $dispatcher);

        $connection->transaction(function () use ($connection, $dispatcher, $release): void {
            $this->createAuthor('Before');
            // a savepoint the subscriber sees, released or rolled back: it is forgotten either way
            $connection->beginTransaction();
            $this->createAuthor('Seen savepoint');
            $release ? $connection->commit() : $connection->rollBack();

            $connection->unsetEventDispatcher();
            $connection->beginTransaction();
            $connection->setEventDispatcher($dispatcher);

            $this->createAuthor('Unknown savepoint');
            $connection->rollBack();
        });

        $names = $this->authorNames();
        $this->assertContains('Before', $names);
        $this->assertSame($release, \in_array('Seen savepoint', $names, true));
        $this->assertContains('Unknown savepoint', $names);
    }

    public function testAuditEntriesAreWrittenBeforeTheCommit(): void
    {
        $connection = $this->getDefaultConnection();
        $dispatcher = $connection->getEventDispatcher();
        $this->assertInstanceOf(Dispatcher::class, $dispatcher);
        $countBefore = $this->authorInsertions();
        $countAtCommit = null;

        // a listener registered after the subscriber, run just before the COMMIT
        $dispatcher->listen(TransactionCommitting::class, function () use (&$countAtCommit): void {
            $countAtCommit = $this->authorInsertions();
        });

        $connection->transaction(fn (): Author => $this->createAuthor('In the transaction'));

        $this->assertSame($countBefore + 1, $countAtCommit);
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function testAFailedAuditRollsTheChangesBack(bool $closure): void
    {
        $connection = $this->getDefaultConnection();
        $authors = Author::query()->count();
        $failure = new \RuntimeException('audit storage down');
        $this->provider->getAuditor()->getEventDispatcher()->addListener(
            LifecycleEvent::class,
            static function () use ($failure): never {
                throw $failure;
            },
            1
        );

        try {
            if ($closure) {
                $connection->transaction(fn (): Author => $this->createAuthor('Not committed'));
            } else {
                $connection->beginTransaction();
                $this->createAuthor('Not committed');
                $connection->commit();
            }

            $this->fail('The failure of the audit must be thrown.');
        } catch (\RuntimeException $runtimeException) {
            $this->assertSame($failure, $runtimeException);
        }

        $this->assertSame(0, $connection->transactionLevel());
        $this->assertSame($authors, Author::query()->count());
    }

    private function createAuthor(string $fullname): Author
    {
        $author = new Author();
        $author->fullname = $fullname;
        $author->email = mb_strtolower(str_replace([' ', ','], '', $fullname)).'@example.com';
        $author->save();

        return $author;
    }

    private function authorInsertions(): int
    {
        return $this->countEntries(Author::class, TransactionType::INSERT);
    }

    /**
     * New values of the fullname in the audit entries of the authors.
     *
     * @return list<mixed>
     */
    private function authorNames(): array
    {
        return \array_map(
            static fn (Entry $entry): mixed => $entry->getDiffs()['fullname']['new'] ?? null,
            $this->reader()->createQuery(Author::class, ['page_size' => null])->execute()
        );
    }

    private function countEntries(string $entity, string $type): int
    {
        return $this->reader()->createQuery($entity, ['type' => $type, 'page_size' => null])->count();
    }

    private function reader(): Reader
    {
        return new Reader($this->provider);
    }
}
