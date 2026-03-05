<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Eloquent\Tests\Auditing\Transaction;

use DH\Auditor\Model\Entry;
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
final class TransactionProcessorTest extends TestCase
{
    use BlogSchemaSetupTrait;

    public function testInsertCreatesAuditEntry(): void
    {
        $entries = $this->reader()->createQuery(Author::class, ['type' => TransactionType::INSERT, 'page_size' => null])->execute();
        $this->assertCount(3, $entries);

        $entry = $entries[0];
        $this->assertSame(TransactionType::INSERT, $entry->type);
        $this->assertNotEmpty($entry->transactionHash);

        // diffs should contain the @source key and field values
        $diffs = $entry->getDiffs(true);
        $this->assertArrayHasKey('@source', $diffs);
    }

    public function testUpdateCreatesAuditEntry(): void
    {
        $entries = $this->reader()->createQuery(Author::class, ['type' => TransactionType::UPDATE, 'page_size' => null])->execute();
        $this->assertCount(1, $entries);

        $entry = $entries[0];
        $diffs = $entry->getDiffs();
        $this->assertArrayHasKey('fullname', $diffs);
        $this->assertSame('John', $diffs['fullname']['old']);
        $this->assertSame('John Doe', $diffs['fullname']['new']);
    }

    public function testDeleteCreatesAuditEntry(): void
    {
        $entries = $this->reader()->createQuery(Author::class, ['type' => TransactionType::REMOVE, 'page_size' => null])->execute();
        $this->assertCount(1, $entries);
        $this->assertSame(TransactionType::REMOVE, $entries[0]->type);
    }

    public function testAssociateCreatesAuditEntry(): void
    {
        $entries = $this->reader()->createQuery(Post::class, ['type' => TransactionType::ASSOCIATE, 'page_size' => null])->execute();
        $this->assertCount(8, $entries);

        $entry = $entries[0];
        $diffs = $entry->getDiffs();
        $this->assertArrayHasKey('source', $diffs);
        $this->assertArrayHasKey('target', $diffs);
        $this->assertSame(Tag::class, $diffs['target']['class']);
    }

    public function testDissociateCreatesAuditEntry(): void
    {
        $entries = $this->reader()->createQuery(Post::class, ['type' => TransactionType::DISSOCIATE, 'page_size' => null])->execute();
        $this->assertCount(2, $entries);
        $this->assertSame(TransactionType::DISSOCIATE, $entries[0]->type);
    }

    public function testBlameInfoIsPopulated(): void
    {
        $entries = $this->reader()->createQuery(Author::class, ['type' => TransactionType::INSERT, 'page_size' => null])->execute();
        $entry = $entries[0];
        $this->assertNotNull($entry->userId);
        $this->assertNotNull($entry->username);
        $this->assertSame('1.2.3.4', $entry->ip);
        $this->assertSame('main', $entry->userFirewall);
    }

    public function testTransactionHashGroupsRelatedChanges(): void
    {
        // All inserts from transaction #1 share the same hash
        $allInserts = $this->reader()->createQuery(Author::class, ['type' => TransactionType::INSERT, 'page_size' => null])->execute();
        $hashes = array_map(static fn (Entry $e) => $e->transactionHash, $allInserts);
        $this->assertCount(1, array_unique($hashes)); // all 3 authors in same transaction hash
    }

    public function testInsertDiffsContainNewValues(): void
    {
        $entries = $this->reader()->createQuery(Author::class, ['type' => TransactionType::INSERT, 'page_size' => null])->execute();
        // Find the author with fullname 'John'
        $johnEntry = null;
        foreach ($entries as $entry) {
            $diffs = $entry->getDiffs();
            if (isset($diffs['fullname']['new']) && 'John' === $diffs['fullname']['new']) {
                $johnEntry = $entry;

                break;
            }
        }

        $this->assertInstanceOf(Entry::class, $johnEntry, 'Could not find John in audit entries');
        $diffs = $johnEntry->getDiffs();
        $this->assertSame('John', $diffs['fullname']['new']);
        $this->assertArrayNotHasKey('old', $diffs['fullname']);
    }

    public function testSoftDeleteNotAppliedToAuthorDelete(): void
    {
        // Author has no SoftDeletes trait, so delete should NOT have soft_delete in extra_data
        $entries = $this->reader()->createQuery(Author::class, ['type' => TransactionType::REMOVE, 'page_size' => null])->execute();
        $this->assertCount(1, $entries);
        // No soft_delete flag for hard deletes
        $extraData = $entries[0]->extraData;
        $this->assertNull($extraData); // No extra_data for hard deletes (no global extra_data provider)
    }

    public function testTagsAuditOnlyContainsInserts(): void
    {
        $total = $this->reader()->createQuery(Tag::class, ['page_size' => null])->count();
        $inserts = $this->reader()->createQuery(Tag::class, ['type' => TransactionType::INSERT, 'page_size' => null])->count();
        $this->assertSame($total, $inserts);
    }

    private function reader(): Reader
    {
        return new Reader($this->provider);
    }
}
