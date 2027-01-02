<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Eloquent\Tests\Persistence;

use DH\Auditor\Auditor;
use DH\Auditor\Configuration as AuditorConfiguration;
use DH\Auditor\Event\LifecycleEvent;
use DH\Auditor\EventSubscriber\AuditEventSubscriber;
use DH\Auditor\Provider\AbstractProvider;
use DH\Auditor\Provider\ConfigurationInterface;
use DH\Auditor\Provider\Eloquent\Configuration;
use DH\Auditor\Provider\Eloquent\EloquentProvider;
use DH\Auditor\Provider\Eloquent\Persistence\AuditInsertBuffer;
use DH\Auditor\Provider\Eloquent\Persistence\Schema\SchemaManager;
use DH\Auditor\Provider\Eloquent\Service\StorageService;
use DH\Auditor\Provider\Eloquent\Tests\Fixtures\Model\Comment;
use DH\Auditor\Provider\Eloquent\Tests\Fixtures\Model\Post;
use DH\Auditor\Provider\Eloquent\Tests\Fixtures\Model\Tag;
use DH\Auditor\Provider\Eloquent\Tests\Traits\Schema\BlogSchemaSetupTrait;
use DH\Auditor\Provider\ProviderInterface;
use Illuminate\Database\Capsule\Manager;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Events\Dispatcher;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\OptionsResolver\Exception\InvalidOptionsException;

/**
 * The "batch_size" option: audit entries written with multi-row INSERT statements.
 *
 * @internal
 */
#[Small]
final class BatchInsertTest extends TestCase
{
    use BlogSchemaSetupTrait;

    private const int BATCH_SIZE = 1_000;

    public function testTheOptionIsAutoByDefault(): void
    {
        $this->assertTrue(new Configuration([])->isBatchSizeAuto());
        $this->assertSame(Configuration::AUTO_BATCH_SIZE, new Configuration([])->getBatchSize());
        $this->assertTrue(new Configuration(['batch_size' => Configuration::BATCH_SIZE_AUTO])->isBatchSizeAuto());
        $this->assertFalse(new Configuration(['batch_size' => 500])->isBatchSizeAuto());
        $this->assertSame(500, new Configuration(['batch_size' => 500])->getBatchSize());
        $this->assertSame(0, new Configuration(['batch_size' => 0])->getBatchSize());
    }

    #[DataProvider('provideAnInvalidBatchSizeIsRefusedCases')]
    public function testAnInvalidBatchSizeIsRefused(int|string $batchSize): void
    {
        $this->expectException(InvalidOptionsException::class);

        new Configuration(['batch_size' => $batchSize]);
    }

    /**
     * @return iterable<string, array{int|string}>
     */
    public static function provideAnInvalidBatchSizeIsRefusedCases(): iterable
    {
        yield 'negative' => [-1];

        yield 'another string' => ['500'];
    }

    public function testAutoBatchSizeBuffersWhenNothingCanReadTheIds(): void
    {
        $this->useBatchSize(Configuration::BATCH_SIZE_AUTO);
        $payloads = $this->recordPayloadsBeforeTheAuditor();
        $this->saveTwoComments();

        $this->assertCount(2, $payloads);
        foreach ($payloads as $payload) {
            $this->assertArrayNotHasKey('id', $payload, 'A listener that runs before the auditor cannot read the id: the entries are buffered.');
        }

        $this->assertSame(2, Manager::table('comments_audit')->where('type', 'insert')->whereIn('object_id', Comment::query()->whereIn('body', ['First', 'Second'])->pluck('id')->map(\strval(...))->all())->count());
    }

    #[DataProvider('provideAutoBatchSizeWritesOneByOneForALaterListenerCases')]
    public function testAutoBatchSizeWritesOneByOneForALaterListener(int $priority): void
    {
        $this->useBatchSize(Configuration::BATCH_SIZE_AUTO);
        $payloads = new \ArrayObject();
        $this->provider->getAuditor()->getEventDispatcher()->addListener(LifecycleEvent::class, static function (LifecycleEvent $event) use ($payloads): void {
            $payloads[] = $event->getPayload();
        }, $priority);
        $this->saveTwoComments();

        $this->assertCount(2, $payloads);
        foreach ($payloads as $payload) {
            $this->assertIsInt($payload['id'] ?? null, 'A listener that runs after the auditor could read the id.');
        }
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function provideAutoBatchSizeWritesOneByOneForALaterListenerCases(): iterable
    {
        yield 'after the auditor' => [AuditEventSubscriber::PRIORITY - 1];

        yield 'at the priority of the auditor, registered after it' => [AuditEventSubscriber::PRIORITY];
    }

    public function testAutoBatchSizeWritesOneByOneWhenTheAuditorIsNotListed(): void
    {
        $this->useBatchSize(Configuration::BATCH_SIZE_AUTO);
        $dispatcher = $this->provider->getAuditor()->getEventDispatcher();
        $subscribers = array_filter($dispatcher->getListeners(LifecycleEvent::class), static fn (mixed $listener): bool => $listener instanceof AuditEventSubscriber);
        $this->assertCount(1, $subscribers);
        $subscriber = reset($subscribers);
        // a decorator of the subscriber
        $dispatcher->removeListener(LifecycleEvent::class, $subscriber);
        $payloads = new \ArrayObject();
        $dispatcher->addListener(LifecycleEvent::class, static function (LifecycleEvent $event) use ($subscriber, $payloads): void {
            $subscriber($event);
            $payloads[] = $event->getPayload();
        }, AuditEventSubscriber::PRIORITY);
        $this->saveTwoComments();

        $this->assertCount(2, $payloads);
        foreach ($payloads as $payload) {
            $this->assertIsInt($payload['id'] ?? null, 'Nothing tells which listeners run after the auditor.');
        }
    }

    public function testAutoBatchSizeWritesOneByOneForALaterStorageProvider(): void
    {
        $this->useBatchSize(Configuration::BATCH_SIZE_AUTO);
        $payloads = $this->recordPayloadsBeforeTheAuditor();
        $other = $this->createStub(ProviderInterface::class);
        $other->method('supportsStorage')->willReturn(true);
        $auditor = $this->provider->getAuditor();
        $auditor->registerProvider($other);
        $this->assertSame(0, $this->provider->batchSize(), 'A storage provider registered after this one could read the id.');

        $auditor->disableStorage($other);
        $this->assertSame(Configuration::AUTO_BATCH_SIZE, $this->provider->batchSize(), 'A provider that does not store reads nothing.');
        $this->saveTwoComments();
        $this->assertCount(2, $payloads);
        $this->assertArrayNotHasKey('id', $payloads[0]);
    }

    public function testAutoBatchSizeWritesOneByOneForAnEarlierStorageProvider(): void
    {
        $auditor = $this->createAuditor();
        $other = $this->createStub(ProviderInterface::class);
        $other->method('supportsStorage')->willReturn(true);
        $auditor->registerProvider($other);
        $provider = new EloquentProvider($this->createProviderConfiguration(['batch_size' => Configuration::BATCH_SIZE_AUTO]));
        $provider->registerStorageService(new StorageService('default', $this->getDefaultConnection()));
        $auditor->registerProvider($provider);

        $this->assertSame(0, $provider->batchSize(), 'The failure of this provider is ignored while another one stores the entry, which a buffer cannot follow.');

        $auditor->disableStorage($other);
        $this->assertSame(Configuration::AUTO_BATCH_SIZE, $provider->batchSize());
    }

    public function testAutoBatchSizeFindsTheAuditorListedAsAMethod(): void
    {
        $auditor = new Auditor(new AuditorConfiguration(['timezone' => 'UTC']), new EventDispatcher(), false);
        $auditor->getEventDispatcher()->addListener(LifecycleEvent::class, [new AuditEventSubscriber($auditor), '__invoke'], AuditEventSubscriber::PRIORITY);
        $provider = new EloquentProvider($this->createProviderConfiguration(['batch_size' => Configuration::BATCH_SIZE_AUTO]));
        $provider->registerStorageService(new StorageService('default', $this->getDefaultConnection()));
        $auditor->registerProvider($provider);

        $this->assertSame(Configuration::AUTO_BATCH_SIZE, $provider->batchSize());
    }

    public function testEveryEntryIsWritten(): void
    {
        $payloads = $this->recordPayloads();

        $this->getDefaultConnection()->transaction(static function (): void {
            $post = Post::findOrFail(1);
            $post->title = 'Batched';
            $post->save();

            Comment::create(['body' => 'New', 'author' => 'Yoda', 'post_id' => 1]);
            Tag::findOrFail(5)->delete();
            Post::findOrFail(2)->tags()->attach([3]);
        });

        $this->assertCount(4, $payloads);
        foreach ($payloads as $payload) {
            $row = Manager::table($payload['table'])
                ->where('transaction_id', $payload['transaction_id'])
                ->where('object_id', $payload['object_id'])
                ->where('type', $payload['type'])
                ->first()
            ;
            $this->assertInstanceOf(\stdClass::class, $row, \sprintf('The %s entry of %s#%s is written.', $payload['type'], $payload['entity'], $payload['object_id']));
            // MySQL does not keep the order of the keys of JSON columns
            $this->assertSame($this->decoded($payload['diffs']), $this->decoded($row->diffs));
            $this->assertSame($this->decoded($payload['blame']), $this->decoded($row->blame));
            $this->assertSame(2, (int) $row->schema_version);
            // the entry is not written yet when it is persisted
            $this->assertArrayNotHasKey('id', $payload);
        }
    }

    public function testEntriesAreWrittenRightBeforeTheCommit(): void
    {
        $before = Manager::table('posts_audit')->count();
        $during = null;

        $this->getDefaultConnection()->transaction(static function () use (&$during): void {
            $post = Post::findOrFail(1);
            $post->title = 'Batched';
            $post->save();

            $during = Manager::table('posts_audit')->count();
        });

        $this->assertSame($before, $during);
        $this->assertSame($before + 1, Manager::table('posts_audit')->count());
    }

    public function testEntriesAreWrittenAsSoonAsTheBatchSizeIsReached(): void
    {
        $this->useBatchSize(2);
        $before = Manager::table('tags_audit')->count();
        $written = [];
        $this->provider->getAuditor()->getEventDispatcher()->addListener(
            LifecycleEvent::class,
            static function () use (&$written): void {
                $written[] = Manager::table('tags_audit')->count();
            },
            1_000,
        );

        $this->getDefaultConnection()->transaction(static function (): void {
            foreach ([1, 2, 3, 4, 5] as $id) {
                $tag = Tag::findOrFail($id);
                $tag->title .= ' (changed)';
                $tag->save();
            }
        });

        // seen by each entry before it is persisted: two entries are written at a time
        $this->assertSame([$before, $before, $before + 2, $before + 2, $before + 4], $written);
        $this->assertSame($before + 5, Manager::table('tags_audit')->count());
    }

    public function testManyEntriesAreWrittenBySeveralStatements(): void
    {
        $this->getDefaultConnection()->transaction(static function (): void {
            for ($i = 0; $i < 250; ++$i) {
                Tag::create(['title' => 'Tag '.$i]);
            }
        });

        $this->assertSame(250, Manager::table('tags_audit')->where('type', 'insert')->where('id', '>', 5)->count());
    }

    public function testEntriesAreWrittenRightAwayInAutoCommitMode(): void
    {
        $before = Manager::table('posts_audit')->count();

        $post = Post::findOrFail(1);
        $post->title = 'Auto-commit';
        $post->save();

        $this->assertSame($before + 1, Manager::table('posts_audit')->count());
    }

    public function testAutoCommitModeReusesThePreparedStatementOfTheProvider(): void
    {
        $pdo = $this->getDefaultConnection()->getPdo();
        $statement = $this->provider->prepareRowInsert($pdo, 'posts_audit', EloquentProvider::COLUMNS);
        $this->assertSame($statement, $this->provider->prepareRowInsert($pdo, 'posts_audit', EloquentProvider::COLUMNS), 'The statement is prepared once per connection and table.');

        $post = Post::findOrFail(1);
        $post->title = 'Auto-commit';
        $post->save();

        // a statement prepared for each change costs a round trip on PostgreSQL, which prepares on the server
        $this->assertSame(1, $statement->rowCount(), 'A single buffered entry is written by the statement of the provider.');

        $this->provider->reset();
        $this->assertNotSame($statement, $this->provider->prepareRowInsert($pdo, 'posts_audit', EloquentProvider::COLUMNS), 'reset() forgets the prepared statements.');
    }

    public function testAStatementIsPreparedAgainForOtherColumns(): void
    {
        $pdo = $this->getDefaultConnection()->getPdo();
        $statement = $this->provider->prepareRowInsert($pdo, 'posts_audit', EloquentProvider::COLUMNS);

        $this->assertNotSame($statement, $this->provider->prepareRowInsert($pdo, 'posts_audit', ['type']));
    }

    public function testTheStatementsOfAConnectionNoLongerUsedAreReleased(): void
    {
        $storage = $this->getDefaultConnection()->getPdo();
        $statement = $this->provider->prepareRowInsert($storage, 'posts_audit', EloquentProvider::COLUMNS);
        $closed = new \PDO('sqlite::memory:');
        $closed->exec('CREATE TABLE posts_audit (type TEXT)');
        $this->provider->prepareRowInsert($closed, 'posts_audit', ['type']);
        $released = \WeakReference::create($closed);
        unset($closed);

        // a PDO that no storage connection uses (one replaced by a reconnection) is kept by its statement until the
        // next statement is prepared
        $this->assertInstanceOf(\PDO::class, $released->get());

        $this->provider->prepareRowInsert($storage, 'comments_audit', EloquentProvider::COLUMNS);

        $this->assertNull($released->get(), 'The statements of a PDO no storage connection uses are dropped.');
        $this->assertSame($statement, $this->provider->prepareRowInsert($storage, 'posts_audit', EloquentProvider::COLUMNS), 'The statements of the storage connections are kept.');
    }

    public function testRootRowsAreWrittenToo(): void
    {
        $entities = $this->configuration()->getEntities();
        $entities[Comment::class]['roots'] = ['post'];
        $this->configuration()->setEntities($entities);
        new SchemaManager($this->provider)->updateAuditSchema();

        $this->getDefaultConnection()->transaction(static function (): void {
            Comment::create(['body' => 'New', 'author' => 'Yoda', 'post_id' => 3]);
        });

        $this->assertSame(1, Manager::table('audit_root')->where('root_class', Post::class)->where('root_id', '3')->count());
    }

    public function testAFailureToWriteTheEntriesFailsTheCommit(): void
    {
        Manager::schema()->drop('posts_audit');

        try {
            $this->getDefaultConnection()->transaction(static function (): void {
                $post = Post::findOrFail(1);
                $post->title = 'Never committed';
                $post->save();
            });
            $this->fail('The commit fails.');
        } catch (\PDOException $pdoException) {
            $this->assertStringContainsString('posts_audit', $pdoException->getMessage());
        }

        $this->assertSame(0, $this->getDefaultConnection()->transactionLevel());
        $this->assertSame('First post', Post::findOrFail(1)->title);
    }

    public function testAFailureOfAnEarlyFlushFailsTheCommit(): void
    {
        $this->useBatchSize(1);
        Manager::schema()->drop('posts_audit');

        try {
            $this->getDefaultConnection()->transaction(static function (): void {
                $post = Post::findOrFail(1);
                $post->title = 'Never committed';
                $post->save();

                $tag = Tag::findOrFail(1);
                $tag->title = 'Never committed';
                $tag->save();
            });
            $this->fail('The commit fails.');
        } catch (\PDOException $pdoException) {
            $this->assertStringContainsString('posts_audit', $pdoException->getMessage());
        }

        $this->assertSame('First post', Post::findOrFail(1)->title);
        $this->assertSame('techno', Tag::findOrFail(1)->title);
    }

    public function testAnEntryPersistedOutsideOfACommitIsWrittenRightAway(): void
    {
        $this->getDefaultConnection()->transaction(static function (): void {
            $post = Post::findOrFail(1);
            $post->title = 'Batched';
            $post->save();
        });

        $payload = (array) Manager::table('posts_audit')->orderByDesc('id')->first();
        unset($payload['id']);
        $event = new LifecycleEvent([...$payload, 'entity' => Post::class, 'table' => 'posts_audit']);
        $this->provider->persist($event);

        $this->assertIsInt($event->getPayload()['id'] ?? null);
    }

    public function testWithoutTheOptionTheIdOfTheEntryIsInThePayload(): void
    {
        $this->useBatchSize(0);
        $payloads = $this->recordPayloads();

        $this->getDefaultConnection()->transaction(static function (): void {
            $post = Post::findOrFail(1);
            $post->title = 'Not batched';
            $post->save();
        });

        $this->assertCount(1, $payloads);
        $this->assertIsInt($payloads[0]['id'] ?? null);
    }

    public function testAFailedWriteInAutoCommitModeIsNotReplayed(): void
    {
        Manager::schema()->drop('posts_audit');

        try {
            $post = Post::findOrFail(1);
            $post->title = 'Auto-commit';
            $post->save();
            $this->fail('The write fails.');
        } catch (\PDOException $pdoException) {
            $this->assertStringContainsString('posts_audit', $pdoException->getMessage());
        }

        new SchemaManager($this->provider)->updateAuditSchema();
        $tag = Tag::findOrFail(1);
        $tag->title = 'Auto-commit';
        $tag->save();

        // the change of the failed write is not written with the next one
        $this->assertSame(0, Manager::table('posts_audit')->count());
        $this->assertSame(1, Manager::table('tags_audit')->where('object_id', '1')->where('type', 'update')->count());
    }

    public function testTheBufferOfAnotherCommitIsRestored(): void
    {
        $before = Manager::table('posts_audit')->count();
        $outer = new AuditInsertBuffer(self::BATCH_SIZE);
        $this->provider->useInsertBuffer($outer);

        $this->getDefaultConnection()->transaction(static function (): void {
            $post = Post::findOrFail(1);
            $post->title = 'Inner commit';
            $post->save();
        });

        $this->assertSame($outer, $this->provider->useInsertBuffer(null));
        // the entries of the inner commit are written by it
        $this->assertCount(0, $outer);
        $this->assertSame($before + 1, Manager::table('posts_audit')->count());
    }

    public function testResetForgetsTheBuffer(): void
    {
        $this->provider->useInsertBuffer(new AuditInsertBuffer(self::BATCH_SIZE));
        $this->provider->reset();

        $this->assertNull($this->provider->useInsertBuffer(null));
    }

    /**
     * The auditor ignores the exception of a storage provider when another one persisted the entry: the failure to
     * buffer an entry must still fail the commit, as the failure to write it does.
     */
    public function testAFailureToBufferAnEntryFailsTheCommit(): void
    {
        $other = new class extends AbstractProvider {
            public function __construct()
            {
                $this->configuration = new class implements ConfigurationInterface {};
            }

            public function persist(LifecycleEvent $event): void {}

            public function supportsStorage(): bool
            {
                return true;
            }

            public function supportsAuditing(): bool
            {
                return false;
            }
        };
        $this->provider->getAuditor()->registerProvider($other);
        $this->provider->registerStorageService(new StorageService('other', $this->getDefaultConnection()));
        $this->configuration()->setStorageMapper(static fn (): never => throw new \RuntimeException('No storage.'));

        try {
            $this->getDefaultConnection()->transaction(static function (): void {
                $post = Post::findOrFail(1);
                $post->title = 'Never committed';
                $post->save();
            });
            $this->fail('The commit fails.');
        } catch (\RuntimeException $runtimeException) {
            $this->assertSame('No storage.', $runtimeException->getMessage());
        }

        $this->assertSame('First post', Post::findOrFail(1)->title);
    }

    /**
     * @return \ArrayObject<int, array<string, mixed>>
     */
    private function recordPayloads(): \ArrayObject
    {
        $payloads = new \ArrayObject();
        $this->provider->getAuditor()->getEventDispatcher()->addListener(
            LifecycleEvent::class,
            static function (LifecycleEvent $event) use ($payloads): void {
                $payloads[] = $event->getPayload();
            },
            -2_000_000,
        );

        return $payloads;
    }

    private function configuration(): Configuration
    {
        $configuration = $this->provider->getConfiguration();
        $this->assertInstanceOf(Configuration::class, $configuration);

        return $configuration;
    }

    /**
     * Records the payloads with a listener that runs before the auditor (it cannot read the ids).
     *
     * @return \ArrayObject<int, array<string, mixed>>
     */
    private function recordPayloadsBeforeTheAuditor(): \ArrayObject
    {
        /** @var \ArrayObject<int, array<string, mixed>> $payloads */
        $payloads = new \ArrayObject();
        $this->provider->getAuditor()->getEventDispatcher()->addListener(LifecycleEvent::class, static function (LifecycleEvent $event) use ($payloads): void {
            $payloads[] = $event->getPayload();
        });

        return $payloads;
    }

    private function saveTwoComments(): void
    {
        $this->getDefaultConnection()->transaction(static function (): void {
            Comment::create(['body' => 'First', 'author' => 'Yoda', 'post_id' => 1]);
            Comment::create(['body' => 'Second', 'author' => 'Yoda', 'post_id' => 1]);
        });
    }

    /**
     * Replaces the provider by one with another batch size, on a new event dispatcher so that the changes are not
     * audited twice.
     *
     * @param 'auto'|int<0, max> $batchSize
     */
    private function useBatchSize(int|string $batchSize): void
    {
        $dispatcher = new Dispatcher();
        Model::setEventDispatcher($dispatcher);
        Manager::connection()->setEventDispatcher($dispatcher);
        $this->provider = $this->createEloquentProvider($this->createProviderConfiguration(['batch_size' => $batchSize]));
        $this->configureEntities();
    }

    private function createAndInitEloquentProvider(): void
    {
        $this->provider = $this->createEloquentProvider($this->createProviderConfiguration(['batch_size' => self::BATCH_SIZE]));
    }

    /**
     * Decoded JSON value, keys sorted at every level.
     */
    private function decoded(mixed $json): mixed
    {
        $sort = static function (mixed $value) use (&$sort): mixed {
            if (!\is_array($value)) {
                return $value;
            }

            ksort($value);

            return \array_map($sort, $value);
        };

        return $sort(json_decode((string) $json, true));
    }
}
