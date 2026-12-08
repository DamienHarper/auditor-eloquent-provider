<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Eloquent\Tests\Auditing;

use DH\Auditor\Model\Entry;
use DH\Auditor\Model\TransactionType;
use DH\Auditor\Provider\Eloquent\Persistence\Reader\Reader;
use DH\Auditor\Provider\Eloquent\Tests\Fixtures\Model\Author;
use DH\Auditor\Provider\Eloquent\Tests\Fixtures\Model\Post;
use DH\Auditor\Provider\Eloquent\Tests\Traits\Schema\BlogSchemaSetupTrait;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[Small]
final class ExtraDataTest extends TestCase
{
    use BlogSchemaSetupTrait;

    public function testSoftDeleteSetsExtraDataFlag(): void
    {
        $connection = $this->getDefaultConnection();

        // Soft-delete a post (Post uses SoftDeletes)
        $post = Post::find(1);
        $this->assertNotNull($post);

        $connection->transaction(static function () use ($post): void {
            $post->delete(); // soft delete → sets deleted_at, does NOT hard-delete
        });

        $entries = $this->reader()->createQuery(Post::class, [
            'type' => TransactionType::REMOVE,
            'object_id' => (string) $post->getKey(),
            'page_size' => null,
        ])->execute();

        $this->assertCount(1, $entries);
        $entry = $entries[0];
        $this->assertSame(TransactionType::REMOVE, $entry->type);

        $extraData = $entry->extraData;
        $this->assertNotNull($extraData);
        $this->assertTrue($extraData['soft_delete']);
    }

    public function testForceDeleteDoesNotSetSoftDeleteFlag(): void
    {
        $connection = $this->getDefaultConnection();

        $post = Post::find(2);
        $this->assertNotNull($post);

        // First soft-delete it, then force-delete
        $connection->transaction(static function () use ($post): void {
            $post->forceDelete();
        });

        $entries = $this->reader()->createQuery(Post::class, [
            'type' => TransactionType::REMOVE,
            'object_id' => (string) $post->getKey(),
            'page_size' => null,
        ])->execute();

        $this->assertCount(1, $entries);
        // Force-delete should NOT have soft_delete flag
        $extraData = $entries[0]->extraData;
        $this->assertNull($extraData);
    }

    public function testSoftDeleteRestoreCreatesUpdateEntry(): void
    {
        $connection = $this->getDefaultConnection();

        $post = Post::find(3);
        $this->assertNotNull($post);

        // First soft-delete
        $connection->transaction(static function () use ($post): void {
            $post->delete();
        });

        // Then restore
        $connection->transaction(static function () use ($post): void {
            $post->restore();
        });

        $restoreEntries = $this->reader()->createQuery(Post::class, [
            'type' => TransactionType::UPDATE,
            'object_id' => (string) $post->getKey(),
            'page_size' => null,
        ])->execute();

        $this->assertNotEmpty($restoreEntries);
        // Find the entry with deleted_at in diffs
        $restoreEntry = null;
        foreach ($restoreEntries as $entry) {
            $diffs = $entry->getDiffs();
            if (isset($diffs['deleted_at'])) {
                $restoreEntry = $entry;

                break;
            }
        }

        $this->assertInstanceOf(Entry::class, $restoreEntry, 'No restore entry found in audit');
        $diffs = $restoreEntry->getDiffs();
        $this->assertArrayHasKey('deleted_at', $diffs);
        // Restore sets deleted_at → null: 'new' is null, 'old' has the timestamp
        $this->assertArrayHasKey('new', $diffs['deleted_at']);
        $this->assertNull($diffs['deleted_at']['new']);
        $this->assertNotNull($diffs['deleted_at']['old']);
    }

    public function testGlobalExtraDataProvider(): void
    {
        $this->provider->getAuditor()->getConfiguration()->setExtraDataProvider(
            static fn (): array => ['request_id' => 'abc123']
        );

        $connection = $this->getDefaultConnection();

        $connection->transaction(static function (): void {
            $author = new Author();
            $author->fullname = 'Extra Data Author';
            $author->email = 'extra@test.com';
            $author->save();
        });

        $entries = $this->reader()->createQuery(Author::class, [
            'type' => TransactionType::INSERT,
            'page_size' => null,
        ])->execute();

        // Find the entry for our new author
        $found = null;
        foreach ($entries as $entry) {
            $diffs = $entry->getDiffs();
            if (isset($diffs['fullname']['new']) && 'Extra Data Author' === $diffs['fullname']['new']) {
                $found = $entry;

                break;
            }
        }

        $this->assertInstanceOf(Entry::class, $found);
        $this->assertNotNull($found->extraData);
        $this->assertSame('abc123', $found->extraData['request_id']);
    }

    public function testRemovalsKeepTheExtraDataOfTheProvider(): void
    {
        $this->provider->getAuditor()->getConfiguration()->setExtraDataProvider(
            static fn (): array => ['request_id' => 'abc123']
        );

        $softDeleted = Post::findOrFail(1);
        $softDeleted->delete();

        $forceDeleted = Post::findOrFail(2);
        $forceDeleted->forceDelete();

        $extraData = function (Post $post): mixed {
            $entries = $this->reader()->createQuery(Post::class, ['type' => TransactionType::REMOVE, 'object_id' => (string) $post->getKey(), 'page_size' => null])->execute();
            $this->assertCount(1, $entries);

            $data = $entries[0]->extraData;
            if (\is_array($data)) {
                ksort($data);
            }

            return $data;
        };

        $this->assertSame(['request_id' => 'abc123', 'soft_delete' => true], $extraData($softDeleted));
        $this->assertSame(['request_id' => 'abc123'], $extraData($forceDeleted));
    }

    public function testSoftDeleteFlagReplacesAScalarExtraData(): void
    {
        $this->provider->getAuditor()->getConfiguration()->setExtraDataProvider(static fn (): string => 'batch-42');

        $post = Post::findOrFail(1);
        $post->delete();

        $entries = $this->reader()->createQuery(Post::class, ['type' => TransactionType::REMOVE, 'object_id' => '1', 'page_size' => null])->execute();
        $this->assertSame(['soft_delete' => true], $entries[0]->extraData);
    }

    private function reader(): Reader
    {
        return new Reader($this->provider);
    }
}
