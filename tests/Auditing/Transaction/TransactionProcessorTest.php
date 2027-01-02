<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Eloquent\Tests\Auditing\Transaction;

use DH\Auditor\Blame\BlameContext;
use DH\Auditor\Event\LifecycleEvent;
use DH\Auditor\Model\Entry;
use DH\Auditor\Model\TransactionType;
use DH\Auditor\Provider\Eloquent\Persistence\Reader\Reader;
use DH\Auditor\Provider\Eloquent\Tests\Fixtures\Model\Author;
use DH\Auditor\Provider\Eloquent\Tests\Fixtures\Model\Post;
use DH\Auditor\Provider\Eloquent\Tests\Fixtures\Model\Tag;
use DH\Auditor\Provider\Eloquent\Tests\Traits\Schema\BlogSchemaSetupTrait;
use DH\Auditor\User\User;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Uid\Ulid;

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
        $this->assertSame(2, $entry->schemaVersion);
        $this->assertIsString($entry->transactionId);
        $this->assertTrue(Ulid::isValid($entry->transactionId));
        $this->assertSame(Author::class, $entry->entity);

        $source = $entry->getDiffSource();
        $this->assertIsArray($source);
        $this->assertSame($entry->objectId, (string) $source['id']);
        $this->assertSame(Author::class, $source['class']);
        $this->assertSame('authors', $source['table']);
        // Author has a __toString() method
        $this->assertSame('Luke Skywalker', $source['label']);
    }

    public function testUpdateCreatesAuditEntry(): void
    {
        $entries = $this->reader()->createQuery(Author::class, ['type' => TransactionType::UPDATE, 'page_size' => null])->execute();
        $this->assertCount(1, $entries);

        $diffs = $entries[0]->getDiffs();
        $this->assertSame(['fullname' => ['new' => 'John Doe', 'old' => 'John']], $diffs);
    }

    public function testDeleteCreatesAuditEntry(): void
    {
        $entries = $this->reader()->createQuery(Author::class, ['type' => TransactionType::REMOVE, 'page_size' => null])->execute();
        $this->assertCount(1, $entries);

        $entry = $entries[0];
        $this->assertSame(TransactionType::REMOVE, $entry->type);
        $this->assertSame([], $entry->getDiffs());
        $this->assertSame($entry->objectId, (string) $entry->getDiffSource()['id']);
    }

    public function testAssociateCreatesAuditEntry(): void
    {
        $entries = $this->reader()->createQuery(Post::class, ['type' => TransactionType::ASSOCIATE, 'page_size' => null])->execute();
        $this->assertCount(8, $entries);

        $entry = $entries[0];
        $diffs = $entry->getDiffs();
        $this->assertSame(Post::class, $diffs['source']['class']);
        $this->assertSame('tags', $diffs['source']['field']);
        $this->assertSame(Tag::class, $diffs['target']['class']);
        $this->assertSame('tags', $diffs['target']['table']);
        $this->assertNotNull($diffs['target']['id']);
        $this->assertNull($diffs['target']['field']);
        // the related model is read for its label (Tag::__toString())
        $this->assertSame((string) Tag::query()->findOrFail($diffs['target']['id']), $diffs['target']['label']);
        $this->assertTrue($diffs['is_owning_side']);
        $this->assertSame('post_tag', $diffs['join_table']);
        $target = $entry->getDiffTarget();
        $this->assertIsArray($target);
        ksort($target);
        $this->assertSame($diffs['target'], $target);
    }

    public function testDissociateCreatesAuditEntry(): void
    {
        $entries = $this->reader()->createQuery(Post::class, ['type' => TransactionType::DISSOCIATE, 'page_size' => null])->execute();
        $this->assertCount(2, $entries);
        $this->assertSame(TransactionType::DISSOCIATE, $entries[0]->type);
        $this->assertSame('post_tag', $entries[0]->getDiffs()['join_table']);
    }

    public function testBlameInfoIsPopulated(): void
    {
        $entries = $this->reader()->createQuery(Author::class, ['type' => TransactionType::INSERT, 'page_size' => null])->execute();
        $entry = $entries[0];
        $this->assertNotNull($entry->userId);
        $this->assertContains($entry->username, ['dark.vador', 'anakin.skywalker']);
        $this->assertSame('1.2.3.4', $entry->ip);
        $this->assertSame('main', $entry->userFirewall);
        $this->assertNull($entry->userFqdn);
        $this->assertNull($entry->impersonator);
        $this->assertNull($entry->via);
    }

    public function testPayloadIsSchemaVersion2(): void
    {
        $payloads = $this->capturePayloads(static function (): void {
            $author = new Author();
            $author->fullname = 'Han Solo';
            $author->email = 'someone@example.com';
            $author->save();
        });

        $this->assertCount(1, $payloads);
        $payload = $payloads[0];

        $this->assertSame(2, $payload['schema_version']);
        $this->assertSame('insert', $payload['type']);
        $this->assertTrue(Ulid::isValid($payload['transaction_id']));
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\.\d{6}$/', $payload['created_at']);
        $this->assertIsString($payload['blame']);
        $this->assertSame(['username', 'user_fqdn', 'user_firewall', 'ip'], array_keys(json_decode($payload['blame'], true)));

        foreach (['transaction_hash', 'blame_user', 'blame_user_fqdn', 'blame_user_firewall', 'ip'] as $legacyKey) {
            $this->assertArrayNotHasKey($legacyKey, $payload);
        }

        $diffs = json_decode($payload['diffs'], true);
        $this->assertSame(['source', 'changes'], array_keys($diffs));
        $this->assertSame(['new' => 'Han Solo', 'old' => null], $diffs['changes']['fullname']);
    }

    public function testBlameRecordsTheUserClassAndTheImpersonator(): void
    {
        $this->provider->getAuditor()->getConfiguration()->setUserProvider(
            static fn (): User => new User('1', 'dark.vador', 'App\Models\User', new User('9', 'admin', 'App\Models\Admin'))
        );

        $entry = $this->createAuthorAndReadItsEntry('Han Solo');

        $this->assertSame('1', $entry->userId);
        $this->assertSame('dark.vador', $entry->username);
        $this->assertSame('App\Models\User', $entry->userFqdn);
        // native JSON columns (MySQL) do not keep the order of the keys
        $impersonator = $entry->impersonator;
        $this->assertIsArray($impersonator);
        ksort($impersonator);
        $this->assertSame(['fqdn' => 'App\Models\Admin', 'id' => '9', 'username' => 'admin'], $impersonator);
    }

    public function testBlameContextIsWrittenInVia(): void
    {
        $stack = $this->provider->getAuditor()->getConfiguration()->getBlameContextStack();

        $entry = $stack->run(
            new BlameContext('import', 'Batch #42', ['file' => 'authors.csv'], new User('7', 'importer')),
            fn (): Entry => $this->createAuthorAndReadItsEntry('Leia Organa')
        );

        $via = $entry->via;
        $this->assertIsArray($via);
        ksort($via);
        $this->assertSame(['data' => ['file' => 'authors.csv'], 'label' => 'Batch #42', 'type' => 'import'], $via);
        // the user of the blame context wins over the user provider
        $this->assertSame('7', $entry->userId);
        $this->assertSame('importer', $entry->username);
    }

    public function testBlameContextOfTheFirstChangeAppliesToTheWholeTransaction(): void
    {
        $stack = $this->provider->getAuditor()->getConfiguration()->getBlameContextStack();

        $this->getDefaultConnection()->transaction(static function () use ($stack): void {
            $stack->run(new BlameContext('console', 'app:import'), static function (): void {
                $author = new Author();
                $author->fullname = 'Lando';
                $author->email = 'someone@example.com';
                $author->save();
            });

            $author = new Author();
            $author->fullname = 'Chewie';
            $author->email = 'someone@example.com';
            $author->save();
        });

        $entries = $this->reader()->createQuery(Author::class, ['type' => TransactionType::INSERT, 'page_size' => 2])->execute();
        $this->assertCount(2, $entries);
        foreach ($entries as $entry) {
            $this->assertSame('console', $entry->via['type'] ?? null);
        }
    }

    public function testNoBlameWithoutUserNorSecurityProvider(): void
    {
        $configuration = $this->provider->getAuditor()->getConfiguration();
        $configuration->setUserProvider(static fn (): ?User => null);
        $configuration->setSecurityProvider(static fn (): array => [null, null]);

        $entry = $this->createAuthorAndReadItsEntry('Nobody');

        $this->assertNull($entry->blame);
        $this->assertNull($entry->userId);
    }

    public function testTransactionIdGroupsRelatedChanges(): void
    {
        // All inserts from transaction #1 share the same transaction id
        $allInserts = $this->reader()->createQuery(Author::class, ['type' => TransactionType::INSERT, 'page_size' => null])->execute();
        $transactionIds = \array_map(static fn (Entry $e): ?string => $e->transactionId, $allInserts);
        $this->assertCount(1, array_unique($transactionIds));

        // ...and differ from the ones of the next transactions
        $update = $this->reader()->createQuery(Author::class, ['type' => TransactionType::UPDATE, 'page_size' => null])->execute();
        $this->assertNotSame($transactionIds[0], $update[0]->transactionId);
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
        $this->assertSame(['new' => 'John', 'old' => null], $diffs['fullname']);
        $this->assertSame(['new' => 'john.doe@gmail.com', 'old' => null], $diffs['email']);
    }

    public function testSoftDeleteNotAppliedToAuthorDelete(): void
    {
        // Author has no SoftDeletes trait, so delete should NOT have soft_delete in extra_data
        $entries = $this->reader()->createQuery(Author::class, ['type' => TransactionType::REMOVE, 'page_size' => null])->execute();
        $this->assertCount(1, $entries);
        $this->assertNull($entries[0]->extraData); // No extra_data for hard deletes (no global extra_data provider)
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

    private function createAuthorAndReadItsEntry(string $fullname): Entry
    {
        $author = new Author();
        $author->fullname = $fullname;
        $author->email = 'someone@example.com';
        $author->save();

        $entries = $this->reader()->createQuery(Author::class, ['object_id' => (string) $author->getKey(), 'page_size' => null])->execute();
        $this->assertCount(1, $entries);

        return $entries[0];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function capturePayloads(callable $callback): array
    {
        $payloads = [];
        $this->provider->getAuditor()->getEventDispatcher()->addListener(
            LifecycleEvent::class,
            static function (LifecycleEvent $event) use (&$payloads): void {
                $payloads[] = $event->getPayload();
            },
            1_000,
        );

        $callback();

        return $payloads;
    }
}
