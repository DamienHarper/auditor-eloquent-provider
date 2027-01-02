<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Eloquent\Tests\Persistence;

use DH\Auditor\Provider\Eloquent\Auditing\Snapshot\Snapshotter;
use DH\Auditor\Provider\Eloquent\Configuration;
use DH\Auditor\Provider\Eloquent\Tests\Fixtures\Model\Comment;
use DH\Auditor\Provider\Eloquent\Tests\Fixtures\Model\Post;
use DH\Auditor\Provider\Eloquent\Tests\Fixtures\Model\Tag;
use DH\Auditor\Provider\Eloquent\Tests\Fixtures\StatementLog;
use DH\Auditor\Provider\Eloquent\Tests\Traits\Schema\BlogSchemaSetupTrait;
use Illuminate\Database\Capsule\Manager;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\SQLiteConnection;
use Illuminate\Events\Dispatcher;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;

/**
 * Statements the auditing adds to a write, per scenario and batch size: a guard against performance regressions.
 *
 * The counts are exact, on every platform: a change that adds a statement (a prepare() per entry, a read per model)
 * fails here before any benchmark shows it, and a change that removes one updates the expectation. Only the statements
 * of the auditing are counted: those on the audit tables, and the reads (the scenarios read nothing themselves).
 *
 * @internal
 */
#[Small]
final class StatementCountTest extends TestCase
{
    use BlogSchemaSetupTrait {
        tearDown as private dropTables;
    }

    private const int CHANGES = 3;

    private StatementLog $log;

    protected function tearDown(): void
    {
        StatementLog::detach($this->getDefaultConnection()->getPdo());
        $this->dropTables();
    }

    /**
     * @param array<string, array{prepared: int, executed: int}> $expected
     */
    #[DataProvider('provideOneCreateInAutoCommitModeCases')]
    public function testOneCreateInAutoCommitMode(int|string $batchSize, array $expected): void
    {
        $this->useBatchSize($batchSize);

        $this->createPosts(1);

        $this->assertStatements($expected);
    }

    /**
     * @return iterable<string, array{int|string, array<string, array{prepared: int, executed: int}>}>
     */
    public static function provideOneCreateInAutoCommitModeCases(): iterable
    {
        $expected = ['INSERT posts_audit' => self::statements(1, 1)];

        yield 'batch_size 0' => [0, $expected];

        yield 'batch_size auto' => [Configuration::BATCH_SIZE_AUTO, $expected];

        yield 'batch_size 2' => [2, $expected];
    }

    /**
     * Each change is written right away: its INSERT statement is prepared once and executed for every change.
     *
     * @param array<string, array{prepared: int, executed: int}> $expected
     */
    #[DataProvider('provideSeveralCreatesInAutoCommitModeCases')]
    public function testSeveralCreatesInAutoCommitMode(int|string $batchSize, array $expected): void
    {
        $this->useBatchSize($batchSize);

        $this->createPosts(self::CHANGES);

        $this->assertStatements($expected);
    }

    /**
     * @return iterable<string, array{int|string, array<string, array{prepared: int, executed: int}>}>
     */
    public static function provideSeveralCreatesInAutoCommitModeCases(): iterable
    {
        $expected = ['INSERT posts_audit' => self::statements(1, self::CHANGES)];

        yield 'batch_size 0' => [0, $expected];

        yield 'batch_size auto' => [Configuration::BATCH_SIZE_AUTO, $expected];

        yield 'batch_size 2' => [2, $expected];
    }

    /**
     * @param array<string, array{prepared: int, executed: int}> $expected
     */
    #[DataProvider('provideCreatesInATransactionCases')]
    public function testCreatesInATransaction(int|string $batchSize, array $expected): void
    {
        $this->useBatchSize($batchSize);

        $this->getDefaultConnection()->transaction(fn () => $this->createPosts(self::CHANGES));

        $this->assertStatements($expected);
    }

    /**
     * @return iterable<string, array{int|string, array<string, array{prepared: int, executed: int}>}>
     */
    public static function provideCreatesInATransactionCases(): iterable
    {
        // one statement per entry
        yield 'batch_size 0' => [0, ['INSERT posts_audit' => self::statements(1, self::CHANGES)]];

        // one multi-row statement
        yield 'batch_size auto' => [Configuration::BATCH_SIZE_AUTO, ['INSERT posts_audit' => self::statements(1, 1)]];

        // two rows once the batch is full, the last one at the commit
        yield 'batch_size 2' => [2, ['INSERT posts_audit' => self::statements(2, 2)]];
    }

    /**
     * @param array<string, array{prepared: int, executed: int}> $expected
     */
    #[DataProvider('provideUpdatesInATransactionCases')]
    public function testUpdatesInATransaction(int|string $batchSize, array $expected): void
    {
        $posts = Post::query()->orderBy('id')->limit(self::CHANGES)->get();
        $this->useBatchSize($batchSize);

        $this->getDefaultConnection()->transaction(static function () use ($posts): void {
            foreach ($posts as $post) {
                $post->title = 'Updated '.$post->id;
                $post->save();
            }
        });

        $this->assertStatements($expected);
    }

    /**
     * @return iterable<string, array{int|string, array<string, array{prepared: int, executed: int}>}>
     */
    public static function provideUpdatesInATransactionCases(): iterable
    {
        return self::provideCreatesInATransactionCases();
    }

    /**
     * @param array<string, array{prepared: int, executed: int}> $expected
     */
    #[DataProvider('provideRemovalsInATransactionCases')]
    public function testRemovalsInATransaction(int|string $batchSize, array $expected): void
    {
        $tags = Tag::query()->orderBy('id')->limit(self::CHANGES)->get();
        $this->useBatchSize($batchSize);

        $this->getDefaultConnection()->transaction(static function () use ($tags): void {
            foreach ($tags as $tag) {
                $tag->delete();
            }
        });

        $this->assertStatements(array_combine(
            \array_map(static fn (string $key): string => str_replace('posts_audit', 'tags_audit', $key), array_keys($expected)),
            $expected
        ));
    }

    /**
     * @return iterable<string, array{int|string, array<string, array{prepared: int, executed: int}>}>
     */
    public static function provideRemovalsInATransactionCases(): iterable
    {
        return self::provideCreatesInATransactionCases();
    }

    /**
     * The labels of the targets of the pivot entries are read once per class and transaction.
     *
     * @param array<string, array{prepared: int, executed: int}> $expected
     */
    #[DataProvider('provideAttachmentsInATransactionCases')]
    public function testAttachmentsInATransaction(int|string $batchSize, array $expected): void
    {
        $post = new Post();
        $post->title = 'Tagged';
        $post->body = 'Body';
        $post->save();
        $tagIds = Tag::query()->orderBy('id')->limit(self::CHANGES)->pluck('id')->all();
        $this->useBatchSize($batchSize);

        $this->getDefaultConnection()->transaction(static function () use ($post, $tagIds): void {
            foreach ($tagIds as $tagId) {
                $post->tags()->attach($tagId);
            }
        });

        $this->assertStatements($expected);
    }

    /**
     * @return iterable<string, array{int|string, array<string, array{prepared: int, executed: int}>}>
     */
    public static function provideAttachmentsInATransactionCases(): iterable
    {
        $read = ['SELECT tags' => self::statements(1, 1)];

        yield 'batch_size 0' => [0, ['INSERT posts_audit' => self::statements(1, self::CHANGES)] + $read];

        yield 'batch_size auto' => [Configuration::BATCH_SIZE_AUTO, ['INSERT posts_audit' => self::statements(1, 1)] + $read];

        yield 'batch_size 2' => [2, ['INSERT posts_audit' => self::statements(2, 2)] + $read];
    }

    /**
     * Each entry of a model with roots adds a row to the root index; a root already loaded is not read again.
     *
     * @param array<string, array{prepared: int, executed: int}> $expected
     */
    #[DataProvider('provideCreatesWithRootsInATransactionCases')]
    public function testCreatesWithRootsInATransaction(int|string $batchSize, array $expected): void
    {
        $post = Post::query()->findOrFail(1);
        $this->useBatchSize($batchSize, [Comment::class => ['enabled' => true, 'roots' => ['post']]]);

        $this->getDefaultConnection()->transaction(static function () use ($post): void {
            for ($i = 1; $i <= self::CHANGES; ++$i) {
                $comment = new Comment();
                $comment->body = 'Comment '.$i;
                $comment->author = 'Author '.$i;
                $comment->post()->associate($post);
                $comment->save();
            }
        });

        $this->assertStatements($expected);
    }

    /**
     * @return iterable<string, array{int|string, array<string, array{prepared: int, executed: int}>}>
     */
    public static function provideCreatesWithRootsInATransactionCases(): iterable
    {
        yield 'batch_size 0' => [0, [
            'INSERT audit_root' => self::statements(1, self::CHANGES),
            'INSERT comments_audit' => self::statements(1, self::CHANGES),
        ]];

        yield 'batch_size auto' => [Configuration::BATCH_SIZE_AUTO, [
            'INSERT audit_root' => self::statements(1, 1),
            'INSERT comments_audit' => self::statements(1, 1),
        ]];

        // an entry and its root row fill the batch: each flush writes one row per table, by the single-row statements
        yield 'batch_size 2' => [2, [
            'INSERT audit_root' => self::statements(1, self::CHANGES),
            'INSERT comments_audit' => self::statements(1, self::CHANGES),
        ]];
    }

    /**
     * A chained audit table (integrity) adds the lock of its head and its update to each database transaction; its
     * head is created by the first one, and upserted by the second one, which finds it (a head created by a
     * transaction is only known once another one finds it: the first one may be rolled back).
     *
     * @param array<string, array{prepared: int, executed: int}> $expected
     */
    #[DataProvider('provideChainedCreatesInAutoCommitModeCases')]
    public function testChainedCreatesInAutoCommitMode(int|string $batchSize, array $expected): void
    {
        $this->useBatchSize($batchSize, integrity: true);

        $this->createPosts(self::CHANGES);

        $this->assertStatements($expected);
    }

    /**
     * @return iterable<string, array{int|string, array<string, array{prepared: int, executed: int}>}>
     */
    public static function provideChainedCreatesInAutoCommitModeCases(): iterable
    {
        $expected = [
            'INSERT audit_chain' => self::statements(2, 2),
            'INSERT posts_audit' => self::statements(1, self::CHANGES),
            'SELECT audit_chain' => self::statements(self::CHANGES, self::CHANGES),
            'UPDATE audit_chain' => self::statements(self::CHANGES, self::CHANGES),
        ];

        yield 'batch_size 0' => [0, $expected];

        yield 'batch_size auto' => [Configuration::BATCH_SIZE_AUTO, $expected];
    }

    /**
     * @param array<string, array{prepared: int, executed: int}> $expected
     */
    #[DataProvider('provideChainedCreatesInATransactionCases')]
    public function testChainedCreatesInATransaction(int|string $batchSize, array $expected): void
    {
        $this->useBatchSize($batchSize, integrity: true);

        $this->getDefaultConnection()->transaction(fn () => $this->createPosts(self::CHANGES));

        $this->assertStatements($expected);
    }

    /**
     * @return iterable<string, array{int|string, array<string, array{prepared: int, executed: int}>}>
     */
    public static function provideChainedCreatesInATransactionCases(): iterable
    {
        $chain = [
            'INSERT audit_chain' => self::statements(1, 1),
            'SELECT audit_chain' => self::statements(1, 1),
            'UPDATE audit_chain' => self::statements(1, 1),
        ];

        yield 'batch_size 0' => [0, ['INSERT posts_audit' => self::statements(1, self::CHANGES)] + $chain];

        yield 'batch_size auto' => [Configuration::BATCH_SIZE_AUTO, ['INSERT posts_audit' => self::statements(1, 1)] + $chain];
    }

    /**
     * The heads of the tables of a transaction are locked by one statement, and saved by one statement executed per
     * table.
     *
     * @param array<string, array{prepared: int, executed: int}> $expected
     */
    #[DataProvider('provideChainedTablesInATransactionCases')]
    public function testChainedTablesInATransaction(int|string $batchSize, array $expected): void
    {
        $this->useBatchSize($batchSize, integrity: true);
        $this->createPosts(2); // the head of posts_audit created, then found (known from then on)
        $post = Post::query()->firstOrFail();
        $this->log->clear();

        $this->getDefaultConnection()->transaction(static function () use ($post): void {
            $post->title = 'Changed';
            $post->save();
            $tag = new Tag();
            $tag->title = 'php';
            $tag->save();
        });

        $this->assertStatements($expected);
    }

    /**
     * @return iterable<string, array{int|string, array<string, array{prepared: int, executed: int}>}>
     */
    public static function provideChainedTablesInATransactionCases(): iterable
    {
        $chain = [
            // the head of tags_audit created, the known one of posts_audit upserted with it: all locked in one order
            'INSERT audit_chain' => self::statements(1, 2),
            'SELECT audit_chain' => self::statements(1, 1),
            'UPDATE audit_chain' => self::statements(1, 2),
        ];

        // the statement of posts_audit was prepared by the first create
        $entries = ['INSERT posts_audit' => self::statements(0, 1), 'INSERT tags_audit' => self::statements(1, 1)];

        yield 'batch_size 0' => [0, $entries + $chain];

        // one row per table: the single-row statements
        yield 'batch_size auto' => [Configuration::BATCH_SIZE_AUTO, $entries + $chain];
    }

    /**
     * A snapshot of a chained table locks the head before it reads the audit table: on SQLite, a transaction that reads
     * before it writes fails when another one writes meanwhile.
     */
    public function testASnapshotLocksTheHeadBeforeItReads(): void
    {
        $this->useBatchSize(Configuration::BATCH_SIZE_AUTO, integrity: true);
        $this->provider->getAuditor()->getConfiguration()->disable();
        $this->createPosts(2);
        $this->provider->getAuditor()->getConfiguration()->enable();
        $this->log->clear();

        $this->assertSame(2, new Snapshotter($this->provider)->snapshot(Post::class)->snapshotted);

        $lock = $this->log->firstExecution('SELECT audit_chain');
        $read = $this->log->firstExecution('SELECT posts_audit');
        $this->assertNotNull($lock);
        $this->assertNotNull($read);
        $this->assertLessThan($read, $lock);
    }

    /**
     * A direct UPDATE costs two reads of its rows, a direct DELETE one; the statements of the models cost none.
     */
    public function testDirectQueries(): void
    {
        $this->createPosts(self::CHANGES);
        $this->useBatchSize(Configuration::BATCH_SIZE_AUTO, options: ['direct_queries' => Configuration::DIRECT_QUERIES_AUDIT]);

        Post::query()->update(['title' => 'x']);
        $this->assertStatements(['SELECT posts' => self::statements(2, 2), 'INSERT posts_audit' => self::statements(1, 1)]);

        $this->log->clear();
        Post::query()->forceDelete();
        $this->assertStatements(['SELECT posts' => self::statements(1, 1), 'INSERT posts_audit' => self::statements(1, 1)]);

        $this->log->clear();
        $this->createPosts(1);
        $this->assertStatements(['INSERT posts_audit' => self::statements(1, 1)]);
    }

    /**
     * @return array{prepared: int, executed: int}
     */
    private static function statements(int $prepared, int $executed): array
    {
        return ['prepared' => $prepared, 'executed' => $executed];
    }

    /**
     * @param array<string, array{prepared: int, executed: int}> $expected
     */
    private function assertStatements(array $expected): void
    {
        if (isset($expected['SELECT audit_chain']) && $this->getDefaultConnection() instanceof SQLiteConnection) {
            // SQLite has no FOR UPDATE: each locking read of the heads writes them unchanged first
            $locks = $expected['SELECT audit_chain'];
            $update = $expected['UPDATE audit_chain'] ?? self::statements(0, 0);
            $expected['UPDATE audit_chain'] = self::statements($update['prepared'] + $locks['prepared'], $update['executed'] + $locks['executed']);
        }

        ksort($expected);
        $this->assertSame($expected, $this->log->counts(
            static fn (string $verb, string $table): bool => 'SELECT' === $verb || str_ends_with($table, '_audit') || \in_array($table, ['audit_root', 'audit_chain'], true)
        ));
    }

    /**
     * A provider with this batch size, then the statements counted from now on.
     *
     * @param array<class-string<Model>, array<string, mixed>> $entities
     * @param array<string, mixed>                             $options
     */
    private function useBatchSize(int|string $batchSize, array $entities = [], bool $integrity = false, array $options = []): void
    {
        $dispatcher = new Dispatcher();
        Model::setEventDispatcher($dispatcher);
        Manager::connection()->setEventDispatcher($dispatcher);
        $this->provider->reset(); // its cached statements would keep the connection open after tearDown()
        $this->provider = $this->createEloquentProvider($this->createProviderConfiguration($options + ['batch_size' => $batchSize, 'integrity' => $integrity]));
        $this->configureEntities();
        if ($integrity) {
            // the hash columns and the integrity tables
            $this->setupAuditSchemas();
        }

        if ([] !== $entities) {
            $this->provider->getConfiguration()->setEntities($entities + $this->provider->getConfiguration()->getEntities());
            $this->setupAuditSchemas();
        }

        $this->log = StatementLog::attach($this->getDefaultConnection()->getPdo());
    }

    private function createPosts(int $count): void
    {
        for ($i = 1; $i <= $count; ++$i) {
            $post = new Post();
            $post->title = 'Post '.$i;
            $post->body = 'Body '.$i;
            $post->save();
        }
    }
}
