<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Eloquent\Tests\Auditing\Snapshot;

use DH\Auditor\Blame\BlameContext;
use DH\Auditor\Exception\InvalidArgumentException;
use DH\Auditor\Provider\Eloquent\Auditing\Snapshot\SnapshotResult;
use DH\Auditor\Provider\Eloquent\Auditing\Snapshot\Snapshotter;
use DH\Auditor\Provider\Eloquent\Auditing\Transaction\TransactionProcessor;
use DH\Auditor\Provider\Eloquent\EloquentProvider;
use DH\Auditor\Provider\Eloquent\Persistence\Schema\SchemaManager;
use DH\Auditor\Provider\Eloquent\Tests\Fixtures\Model\Author;
use DH\Auditor\Provider\Eloquent\Tests\Fixtures\Model\Post;
use DH\Auditor\Provider\Eloquent\Tests\Fixtures\Model\PrefixedKeyAuthor;
use DH\Auditor\Provider\Eloquent\Tests\Fixtures\Model\Tag;
use DH\Auditor\Provider\Eloquent\Tests\Traits\Schema\BlogSchemaSetupTrait;
use DH\Auditor\User\User;
use Illuminate\Database\Capsule\Manager;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[Small]
final class SnapshotterTest extends TestCase
{
    use BlogSchemaSetupTrait;

    public function testSnapshotWritesAnInsertEntryFlaggedAsSnapshot(): void
    {
        $result = new Snapshotter($this->provider)->snapshot(Author::class);

        $this->assertSame(3, $result->read);
        $this->assertSame(3, $result->snapshotted);
        $this->assertSame(0, $result->skipped());

        $rows = $this->auditRows(Author::class);
        $this->assertCount(3, $rows);
        foreach ($rows as $row) {
            $this->assertSame('insert', $row['type']);
            $this->assertSame(2, (int) $row['schema_version']);
            $diffs = $this->decode($row['diffs']);
            $this->assertTrue($diffs['snapshot'], 'The entry carries the snapshot marker.');
            $this->assertSame(Author::class, $diffs['source']['class']);
            $this->assertSame($row['object_id'], (string) $diffs['source']['id']);
        }

        $diffs = $this->decode($rows[0]['diffs']);
        $this->assertEqualsCanonicalizing(['email', 'fullname'], array_keys($diffs['changes']), 'Every audited field but the generated key is recorded.');
        $this->assertSame(['old' => null, 'new' => 'John'], $this->sorted($diffs['changes']['fullname']));
    }

    public function testTheBatchesFollowTheStoredKey(): void
    {
        $this->provider->getConfiguration()->setEntities([PrefixedKeyAuthor::class => ['enabled' => true]]);

        $result = new Snapshotter($this->provider)->snapshot(PrefixedKeyAuthor::class, batchSize: 2);

        $this->assertSame(3, $result->read, 'The next batch starts after the stored key, not after the key read.');
        $this->assertSame(3, $result->snapshotted);
    }

    public function testTheForeignKeysAreRecordedAsTheyAre(): void
    {
        new Snapshotter($this->provider)->snapshot(Post::class);

        $changes = $this->decode($this->auditRows(Post::class)[0]['diffs'])['changes'];
        $this->assertSame(1, (int) $changes['author_id']['new']);
        $this->assertSame('First post', $changes['title']['new']);
    }

    public function testSoftDeletedModelsAreSnapshotted(): void
    {
        $result = new Snapshotter($this->provider)->snapshot(Post::class);

        $this->assertSame(2, $result->snapshotted);
        $this->assertSame(['1', '2'], array_column($this->auditRows(Post::class), 'object_id'));
        $this->assertSame(2, new Snapshotter($this->provider)->count(Post::class));
    }

    public function testSnapshotWritesTheCurrentBlameContext(): void
    {
        $this->provider->getAuditor()->getConfiguration()->getBlameContextStack()->run(
            new BlameContext('console', 'audit:snapshot', user: new User('7', 'ops')),
            fn (): SnapshotResult => new Snapshotter($this->provider)->snapshot(Author::class),
        );

        $row = $this->auditRows(Author::class)[0];
        $this->assertSame('7', $row['blame_id']);
        $blame = $this->decode($row['blame']);
        $this->assertSame('ops', $blame['username']);
        $this->assertSame(['type' => 'console', 'label' => 'audit:snapshot'], $this->sorted($blame['via'], ['type', 'label']));
    }

    public function testSnapshotSkipsModelsThatAlreadyHaveAnHistory(): void
    {
        $author = Author::query()->where('fullname', 'John')->firstOrFail();
        $author->email = 'john@example.com';
        $author->save();

        $snapshotter = new Snapshotter($this->provider);
        $batches = [];
        $first = $snapshotter->snapshot(Author::class, onBatch: static function (int $read, int $snapshotted) use (&$batches): void {
            $batches[] = [$read, $snapshotted];
        });
        $this->assertSame([[3, 2]], $batches);
        $this->assertSame(2, $first->snapshotted, 'The author with an update entry is skipped.');
        $this->assertSame(1, $first->skipped());

        $second = $snapshotter->snapshot(Author::class);
        $this->assertSame(0, $second->snapshotted, 'A second run writes nothing.');
        $this->assertSame(3, $second->skipped());
        $this->assertCount(3, $this->auditRows(Author::class));
    }

    public function testTheHistoriesAreLookedUpByChunks(): void
    {
        Manager::table('authors')->insert(\array_map(static fn (int $i): array => ['fullname' => 'Author '.$i, 'email' => $i.'@example.com'], range(1, 600)));
        $snapshotter = new Snapshotter($this->provider);
        $this->assertSame(603, $snapshotter->snapshot(Author::class, batchSize: 1_000)->snapshotted);

        $result = $snapshotter->snapshot(Author::class, batchSize: 1_000);

        $this->assertSame(603, $result->read);
        $this->assertSame(0, $result->snapshotted, 'The models of every chunk have an history.');
    }

    public function testForceSnapshotsModelsWithAnHistory(): void
    {
        $snapshotter = new Snapshotter($this->provider);
        $snapshotter->snapshot(Author::class);

        $this->assertSame(3, $snapshotter->snapshot(Author::class, force: true)->snapshotted);
        $this->assertCount(6, $this->auditRows(Author::class));
    }

    public function testDryRunWritesNothing(): void
    {
        $author = Author::query()->where('fullname', 'John')->firstOrFail();
        $author->email = 'john@example.com';
        $author->save();

        $result = new Snapshotter($this->provider)->snapshot(Author::class, dryRun: true);

        $this->assertSame(2, $result->snapshotted, 'A dry run counts the models to snapshot.');
        $this->assertCount(1, $this->auditRows(Author::class));
    }

    public function testEachBatchIsOneTransaction(): void
    {
        $batches = [];
        $result = new Snapshotter($this->provider)->snapshot(
            Author::class,
            batchSize: 2,
            onBatch: static function (int $read, int $snapshotted) use (&$batches): void {
                $batches[] = [$read, $snapshotted];
            },
        );

        $this->assertSame([[2, 2], [1, 1]], $batches);
        $this->assertSame(3, $result->snapshotted);

        $rows = $this->auditRows(Author::class);
        $this->assertSame(['1', '2', '3'], array_column($rows, 'object_id'));
        $this->assertSame($rows[0]['transaction_id'], $rows[1]['transaction_id'], 'Models of a batch share a transaction id.');
        $this->assertNotSame($rows[1]['transaction_id'], $rows[2]['transaction_id']);
    }

    public function testABatchOfOneModelReusesThePreparedStatementOfTheProvider(): void
    {
        $statement = $this->provider->prepareRowInsert(
            $this->provider->getStorageServiceForEntity(Author::class)->getConnection()->getPdo(),
            new SchemaManager($this->provider)->getAuditTableName(Author::class),
            EloquentProvider::COLUMNS,
        );

        new Snapshotter($this->provider)->snapshot(Author::class, batchSize: 2);

        // batches of 2, then 1: the last one is written by the statement of the provider
        $this->assertSame(1, $statement->rowCount());
        $this->assertCount(3, $this->auditRows(Author::class));
    }

    public function testAnInterruptedRunKeepsTheBatchesWritten(): void
    {
        $batches = 0;

        try {
            new Snapshotter($this->provider)->snapshot(Author::class, batchSize: 2, onBatch: static function () use (&$batches): void {
                if (2 === ++$batches) {
                    throw new \RuntimeException('Stop.');
                }
            });
            $this->fail('The exception should go through.');
        } catch (\RuntimeException) {
        }

        // the batches read so far are written
        $this->assertCount(3, $this->auditRows(Author::class));
    }

    public function testTheProcessorLeavesOutTheModelsNotAudited(): void
    {
        $this->provider->getConfiguration()->disableAuditFor(Tag::class);
        $models = [Author::query()->findOrFail(1), new Tag(['title' => 'not audited'])];

        $this->assertSame(1, new TransactionProcessor($this->provider)->snapshot($models, '01TESTTRANSACTION000000000', dryRun: true));
    }

    public function testCount(): void
    {
        $this->assertSame(3, new Snapshotter($this->provider)->count(Author::class));
    }

    public function testSnapshotRefusesAModelThatIsNotAudited(): void
    {
        $this->provider->getConfiguration()->setEntities([Post::class => ['enabled' => false]]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('is not audited');

        new Snapshotter($this->provider)->snapshot(Post::class);
    }

    public function testSnapshotRefusesAClassThatIsNotAModel(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('is not an Eloquent model');

        new Snapshotter($this->provider)->count(\stdClass::class);
    }

    public function testSnapshotRefusesABatchSizeBelowOne(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new Snapshotter($this->provider)->snapshot(Author::class, batchSize: 0); // @phpstan-ignore argument.type
    }

    /**
     * Existing data, written without model events.
     */
    private function setupEntities(): void
    {
        Manager::table('authors')->insert([
            ['fullname' => 'John', 'email' => 'john.doe@gmail.com'],
            ['fullname' => 'Chuck Norris', 'email' => 'chuck.norris@gmail.com'],
            ['fullname' => 'Luke Skywalker', 'email' => 'luke.skywalker@gmail.com'],
        ]);
        Manager::table('posts')->insert([
            ['title' => 'First post', 'body' => 'Here is the body', 'author_id' => 1, 'deleted_at' => null],
            ['title' => 'Deleted post', 'body' => 'Gone', 'author_id' => 2, 'deleted_at' => '2026-01-01 00:00:00'],
        ]);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function auditRows(string $entity): array
    {
        $table = new SchemaManager($this->provider)->getAuditTableName($entity);

        return \array_map(
            static fn (object $row): array => \array_map(static fn (mixed $value): mixed => \is_int($value) ? (string) $value : $value, (array) $row),
            Manager::table($table)->orderBy('id')->get()->all(),
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function decode(mixed $json): array
    {
        $this->assertIsString($json);
        $data = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        $this->assertIsArray($data);

        return $data;
    }

    /**
     * MySQL does not keep the order of the keys of a JSON column.
     *
     * @param array<string, mixed> $data
     * @param list<string>         $order
     *
     * @return array<string, mixed>
     */
    private function sorted(mixed $data, array $order = ['old', 'new']): array
    {
        $this->assertIsArray($data);

        return array_replace(array_flip($order), $data);
    }
}
