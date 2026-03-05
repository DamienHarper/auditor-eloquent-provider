<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Eloquent\Tests\Auditing\Event;

use DH\Auditor\Model\TransactionType;
use DH\Auditor\Provider\Eloquent\Persistence\Reader\Reader;
use DH\Auditor\Provider\Eloquent\Tests\Fixtures\Model\Author;
use DH\Auditor\Provider\Eloquent\Tests\Fixtures\Model\Post;
use DH\Auditor\Provider\Eloquent\Tests\Fixtures\Model\Tag;
use DH\Auditor\Provider\Eloquent\Tests\Traits\Schema\BlogSchemaSetupTrait;
use PHPUnit\Framework\Attributes\Small;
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

    private function reader(): Reader
    {
        return new Reader($this->provider);
    }
}
