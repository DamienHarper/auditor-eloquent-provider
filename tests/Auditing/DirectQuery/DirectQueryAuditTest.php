<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Eloquent\Tests\Auditing\DirectQuery;

use DH\Auditor\Event\LifecycleEvent;
use DH\Auditor\Model\Entry;
use DH\Auditor\Provider\Eloquent\Auditing\DirectQuery\DirectQueryEvent;
use DH\Auditor\Provider\Eloquent\Auditing\DirectQuery\DirectQueryOutcome;
use DH\Auditor\Provider\Eloquent\Auditing\DirectQuery\UnauditableQueryException;
use DH\Auditor\Provider\Eloquent\Auditing\DirectQuery\WatchedStatement;
use DH\Auditor\Provider\Eloquent\Configuration;
use DH\Auditor\Provider\Eloquent\Persistence\Reader\Reader;
use DH\Auditor\Provider\Eloquent\Persistence\Revert\Reverter;
use DH\Auditor\Provider\Eloquent\Tests\Fixtures\DirectQuery\AuditedTag;
use DH\Auditor\Provider\Eloquent\Tests\Fixtures\DirectQuery\KeylessTag;
use DH\Auditor\Provider\Eloquent\Tests\Fixtures\DirectQuery\LostPdo;
use DH\Auditor\Provider\Eloquent\Tests\Fixtures\DirectQuery\MiskeyedTag;
use DH\Auditor\Provider\Eloquent\Tests\Fixtures\DirectQuery\PolymorphicTag;
use DH\Auditor\Provider\Eloquent\Tests\Fixtures\DirectQuery\TimestampedTag;
use DH\Auditor\Provider\Eloquent\Tests\Fixtures\DirectQuery\TitledTag;
use DH\Auditor\Provider\Eloquent\Tests\Fixtures\MemoryLogger;
use DH\Auditor\Provider\Eloquent\Tests\Fixtures\Model\Author;
use DH\Auditor\Provider\Eloquent\Tests\Fixtures\Model\Comment;
use DH\Auditor\Provider\Eloquent\Tests\Fixtures\Model\Post;
use DH\Auditor\Provider\Eloquent\Tests\Fixtures\Model\Tag;
use DH\Auditor\Provider\Eloquent\Tests\Fixtures\TestTransactionsManager;
use DH\Auditor\Provider\Eloquent\Tests\Traits\Schema\BlogSchemaSetupTrait;
use Illuminate\Contracts\Events\Dispatcher as DispatcherContract;
use Illuminate\Database\Capsule\Manager;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Events\ConnectionEstablished;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\MySqlConnection;
use Illuminate\Database\QueryException;
use Illuminate\Database\SQLiteConnection;
use Illuminate\Events\Dispatcher;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\OptionsResolver\Exception\InvalidOptionsException;

/**
 * Direct queries with `direct_queries: 'audit'`: their entries, and the statements that cannot be audited.
 *
 * @internal
 */
#[Small]
final class DirectQueryAuditTest extends TestCase
{
    use BlogSchemaSetupTrait;

    private const string NOT_AUDITED = 'A direct {type} statement on "{table}" changed rows of {entities} without model event and could not be audited ({reason}): it ran without audit.';

    private MemoryLogger $logger;

    /** @var list<DirectQueryEvent> */
    private array $events = [];

    /**
     * @param \Closure(): mixed                                              $change
     * @param class-string<Model>                                            $entity
     * @param array<int, array{string, array<string, array<string, mixed>>}> $expected type and changes, by key
     */
    #[DataProvider('provideTheChangesAreAuditedCases')]
    public function testTheChangesAreAudited(\Closure $change, string $entity, array $expected): void
    {
        $change();

        $entries = [];
        foreach ($this->entries($entity) as $entry) {
            $this->assertTrue($entry->isDirect());
            $entries[(int) $entry->objectId] = [$entry->type, $this->sorted($entry->getDiffs())];
        }

        ksort($entries);
        $this->assertSame($expected, $entries);
        $this->assertSame([], $this->logger->records);
        $this->assertCount(1, $this->events);
        $this->assertSame(DirectQueryOutcome::Audited, $this->events[0]->outcome);
        $this->assertSame([$entity], $this->events[0]->entities);
        $this->assertSame(\count($expected), $this->events[0]->changes);
        $this->assertNull($this->events[0]->reason);
        $this->assertSame(0, Manager::connection()->transactionLevel());
    }

    /**
     * @return iterable<string, array{\Closure(): mixed, class-string<Model>, array<int, array{string, array<string, array<string, mixed>>}>}>
     */
    public static function provideTheChangesAreAuditedCases(): iterable
    {
        yield 'update of an Eloquent query' => [
            static fn () => Post::query()->where('id', '<=', 2)->update(['title' => 'x']),
            Post::class,
            [1 => ['update', ['title' => ['new' => 'x', 'old' => 'Post 1']]], 2 => ['update', ['title' => ['new' => 'x', 'old' => 'Post 2']]]],
        ];

        yield 'an update that takes a row out of its own condition' => [
            static fn () => Post::query()->where('title', 'Post 1')->update(['title' => 'x']),
            Post::class,
            [1 => ['update', ['title' => ['new' => 'x', 'old' => 'Post 1']]]],
        ];

        yield 'a row that keeps its values' => [
            static fn () => Post::query()->whereIn('id', [1, 2])->update(['title' => 'Post 1']),
            Post::class,
            [2 => ['update', ['title' => ['new' => 'Post 1', 'old' => 'Post 2']]]],
        ];

        yield 'an expression' => [
            static fn () => Post::query()->where('id', 1)->increment('author_id', 2),
            Post::class,
            [1 => ['update', ['author_id' => ['new' => 3, 'old' => 1]]]],
        ];

        yield 'update of a relation' => [
            static fn () => Post::query()->find(3)->comments()->update(['author' => 'x']),
            Comment::class,
            [2 => ['update', ['author' => ['new' => 'x', 'old' => 'y']]], 3 => ['update', ['author' => ['new' => 'x', 'old' => 'y']]]],
        ];

        yield 'soft delete' => [static fn () => Post::query()->where('id', 1)->delete(), Post::class, [1 => ['remove', []]]];

        yield 'force delete' => [static fn () => Post::query()->where('id', 1)->forceDelete(), Post::class, [1 => ['remove', []]]];

        yield 'query builder' => [static fn () => Manager::table('tags')->whereIn('id', [2, 4])->delete(), Tag::class, [2 => ['remove', []], 4 => ['remove', []]]];

        yield 'no row' => [static fn () => Manager::table('tags')->where('id', 99)->delete(), Tag::class, []];

        yield 'every row' => [static fn () => Manager::connection()->delete('DELETE FROM tags'), Tag::class, array_fill(1, 5, ['remove', []])];

        yield 'raw SQL with an alias, a literal and values' => [
            static fn () => Manager::connection()->update("UPDATE tags AS t SET title = ? WHERE t.id = ? AND t.title <> '?'", ['x', 1]),
            Tag::class,
            [1 => ['update', ['title' => ['new' => 'x', 'old' => 'Tag 1']]]],
        ];

        yield 'raw SQL with named values' => [
            static fn () => Manager::connection()->update('UPDATE tags SET title = :title WHERE id = :id', ['title' => 'x', 'id' => 1]),
            Tag::class,
            [1 => ['update', ['title' => ['new' => 'x', 'old' => 'Tag 1']]]],
        ];

        yield 'raw SQL with named values, given with their colon' => [
            static fn () => Manager::connection()->update('UPDATE tags SET title = :title WHERE id = :id', [':title' => 'x', ':id' => 1]),
            Tag::class,
            [1 => ['update', ['title' => ['new' => 'x', 'old' => 'Tag 1']]]],
        ];

        yield 'saveQuietly()' => [
            static fn () => Tag::query()->find(1)->forceFill(['title' => 'x'])->saveQuietly(),
            Tag::class,
            [1 => ['update', ['title' => ['new' => 'x', 'old' => 'Tag 1']]]],
        ];
    }

    public function testAnActionOfDirectQueriesCanBeReverted(): void
    {
        Manager::connection()->transaction(static function (): void {
            Post::query()->whereIn('id', [1, 2])->update(['title' => 'x']);
            Post::query()->where('id', 3)->delete();
        });
        $entries = $this->entries(Post::class);
        $this->assertCount(3, $entries);
        $transaction = (string) $entries[0]->transactionId;

        new Reverter($this->provider)->revert($transaction);

        $this->assertSame(['Post 1', 'Post 2', 'Post 3'], Post::query()->whereIn('id', [1, 2, 3])->orderBy('id')->pluck('title')->all());
        $written = \array_slice($this->entries(Post::class), 0, 3);
        $this->assertSame([false, false, false], \array_map(static fn (Entry $entry): bool => $entry->isDirect(), $written), 'The revert saves the models.');
    }

    public function testTheEntryTellsTheRowAsAModelWould(): void
    {
        Tag::query()->whereKey(1)->update(['title' => 'x']);

        $entry = $this->entries(Tag::class)[0];
        $this->assertSame(['class' => Tag::class, 'id' => 1, 'label' => 'x', 'table' => 'tags'], array_intersect_key($entry->getDiffSource(), ['id' => 1, 'class' => 1, 'label' => 1, 'table' => 1]));

        Tag::query()->find(2)->delete();
        $this->assertFalse($this->entries(Tag::class)[0]->isDirect());
    }

    public function testASoftDeleteAndARestoration(): void
    {
        Post::query()->whereKey(1)->update(['deleted_at' => '2026-01-01 00:00:00', 'title' => 'x']);
        Post::withTrashed()->whereKey(1)->restore();

        [$restoration, $removal, $update] = $this->entries(Post::class);
        $this->assertSame('update', $update->type);
        $this->assertSame(['title' => ['new' => 'x', 'old' => 'Post 1']], $this->sorted($update->getDiffs()));
        $this->assertSame('remove', $removal->type);
        $this->assertSame(['soft_delete' => true], $removal->extraData);
        $this->assertSame('update', $restoration->type);
        $this->assertSame(['deleted_at'], array_keys($restoration->getDiffs()));
        $this->assertNull($restoration->getDiffs()['deleted_at']['new']);
        $this->assertSame([1, 1], \array_map(static fn (DirectQueryEvent $event): int => $event->changes, $this->events));
    }

    public function testTheRowsRemovedAreKeptWithAFullSnapshot(): void
    {
        $this->useOptions(['full_snapshot_on_remove' => true]);

        Tag::query()->whereKey(1)->delete();
        Post::query()->whereKey(1)->delete();

        $this->assertSame('Tag 1', $this->entries(Tag::class)[0]->getDiffs()['title']['old']);
        $diffs = $this->entries(Post::class)[0]->getDiffs();
        $this->assertSame('Post 1', $diffs['title']['old']);
        $this->assertNull($diffs['deleted_at']['old'] ?? null);
    }

    public function testTheUpdateDateSetByLaravelIsNotAChangeUnlessItIsTheOnlyOne(): void
    {
        Manager::schema()->table('tags', static function ($table): void {
            $table->timestamps();
        });
        $this->provider->getConfiguration()->setEntities([TimestampedTag::class => ['enabled' => true]]);

        TimestampedTag::query()->whereKey(1)->update(['title' => 'x']);
        TimestampedTag::query()->whereKey(2)->touch();

        [$touched, $updated] = $this->entries(TimestampedTag::class);
        $this->assertSame(['title'], array_keys($updated->getDiffs()));
        $this->assertSame(['updated_at'], array_keys($touched->getDiffs()));
    }

    public function testTheRootsOfTheRowsAreIndexed(): void
    {
        $this->useOptions(['entities' => [
            Post::class => ['enabled' => true],
            Comment::class => ['enabled' => true, 'roots' => ['post']],
        ]]);
        $this->provider->getConfiguration()->getEntities();
        $this->setupAuditSchemas();

        Comment::query()->whereKey(1)->update(['post_id' => 2]);
        Comment::query()->whereKey(2)->delete();

        $rows = Manager::table('audit_root')->orderBy('id')->get(['root_id', 'object_id'])->map(static fn (object $row): array => [(string) $row->root_id, (string) $row->object_id])->all();
        sort($rows);
        $this->assertSame([['1', '1'], ['2', '1'], ['3', '2']], $rows);
    }

    public function testTheRootsAreThoseOfTheTimeOfTheStatement(): void
    {
        $this->useOptions(['entities' => [
            Post::class => ['enabled' => true, 'roots' => ['author']],
            Comment::class => ['enabled' => true, 'roots' => ['post.author']],
        ]]);
        $this->provider->getConfiguration()->getEntities();
        $this->setupAuditSchemas();

        Manager::connection()->transaction(static function (): void {
            Comment::query()->whereKey(1)->delete();
            // the author of the removed comment is found through a post that is gone at commit
            Post::query()->whereKey(1)->forceDelete();
            Post::query()->whereKey(2)->update(['deleted_at' => '2026-01-01 00:00:00', 'author_id' => 2]);
        });

        $rows = Manager::table('audit_root')->get(['audit_table', 'root_id', 'object_id'])->map(static fn (object $row): string => $row->audit_table.' '.$row->object_id.' '.$row->root_id)->unique()->values()->all();
        sort($rows);
        $this->assertSame(['comments_audit 1 1', 'posts_audit 1 1', 'posts_audit 2 1', 'posts_audit 2 2'], $rows);
    }

    public function testTheRowsAreLockedAndTheirModelsMadeWithoutEvents(): void
    {
        $retrieved = 0;
        Tag::retrieved(static function () use (&$retrieved): void {
            ++$retrieved;
        });
        $statements = [];
        Manager::connection()->listen(static function (QueryExecuted $event) use (&$statements): void {
            $statements[] = $event->sql;
        });

        Tag::query()->whereKey(1)->update(['title' => 'x']);

        $this->assertSame(0, $retrieved);
        $this->assertCount(3, $statements);
        $this->assertSame('sqlite' !== Manager::connection()->getDriverName(), str_ends_with($statements[0], ' FOR UPDATE'));
        $this->assertSame('sqlite' !== Manager::connection()->getDriverName(), str_ends_with($statements[1], ' FOR UPDATE'));
    }

    public function testARowOfAModelThatIsNotAudited(): void
    {
        $this->provider->getConfiguration()->setEntities([PolymorphicTag::class => ['enabled' => true]]);

        Manager::table('tags')->where('id', '<=', 2)->update(['title' => 'x']);
        Manager::table('tags')->where('id', '<=', 2)->delete();

        $entries = $this->entries(PolymorphicTag::class);
        $this->assertSame(['1', '1'], \array_map(static fn (Entry $entry): string => $entry->objectId, $entries));
        $this->assertSame([1, 1], \array_map(static fn (DirectQueryEvent $event): int => $event->changes, $this->events));
    }

    public function testARowThatADeleteKeeps(): void
    {
        $this->skipUnless('sqlite');
        Manager::connection()->getPdo()->exec('CREATE TRIGGER keep_tag BEFORE DELETE ON tags WHEN OLD.id = 2 BEGIN SELECT RAISE(IGNORE); END');

        Tag::query()->where('id', '<=', 3)->delete();

        $this->assertSame(['1', '3'], $this->sorted(\array_map(static fn (Entry $entry): string => $entry->objectId, $this->entries(Tag::class))));
        $this->assertSame(2, $this->events[0]->changes);
    }

    public function testAConnectionLostWhenTheTransactionBegins(): void
    {
        $this->skipUnless('sqlite');
        $connection = Manager::connection();
        $pdo = $connection->getPdo();
        $lost = $this->copyDatabase($pdo);
        $found = $this->copyDatabase($pdo);
        $connection->setPdo(new LostPdo('sqlite:'.$lost));
        $connection->setReconnector(static function (Connection $connection) use ($found): void {
            $connection->setPdo(new \PDO('sqlite:'.$found));
            $connection->getEventDispatcher()->dispatch(new ConnectionEstablished($connection));
        });

        try {
            Tag::query()->whereKey(1)->update(['title' => 'x']);

            $this->assertCount(1, $this->entries(Tag::class));
            $this->assertSame('x', Tag::query()->find(1)->title);
            $this->assertSame('Tag 1', new \PDO('sqlite:'.$lost)->query('SELECT title FROM tags WHERE id = 1')->fetchColumn());
            $this->assertSame([], $this->logger->records);
            $this->assertSame(0, $connection->transactionLevel());
        } finally {
            $connection->setPdo($pdo);
            $this->provider->reset();
            unlink($lost);
            unlink($found);
        }
    }

    public function testAClosedConnection(): void
    {
        $connection = Manager::connection();
        $pdo = $connection->getPdo();
        $connection->setReconnector(static function (Connection $connection) use ($pdo): void {
            $connection->setPdo($pdo);
        });
        $connection->disconnect();

        Tag::query()->whereKey(1)->delete();

        $this->assertCount(1, $this->entries(Tag::class));

        if ('sqlite' === $connection->getDriverName()) {
            $connection->disconnect();
            $this->expectUnsupported('RETURNING', static fn () => $connection->select('DELETE FROM tags WHERE id = 2 RETURNING id'));
        }
    }

    /**
     * Another transaction commits a change that this one, REPEATABLE READ, does not see without lock.
     */
    public function testTheRowsAreNotReadFromAnOldSnapshot(): void
    {
        $this->skipUnless('mysql');
        $connection = Manager::connection();
        if (str_contains($connection->getServerVersion(), 'MariaDB') || version_compare($connection->getServerVersion(), '10', '>=')) {
            $this->markTestSkipped('MariaDB 11.6+ refuses the statement (innodb_snapshot_isolation).');
        }

        $config = $connection->getConfig();
        $other = new \PDO(\sprintf('mysql:host=%s;port=%d;dbname=%s', $config['host'], $config['port'], $config['database']), $config['username'], $config['password']);

        $connection->transaction(static function () use ($other): void {
            Tag::query()->count();
            $other->exec("UPDATE tags SET title = 'x' WHERE id = 1");
            Tag::query()->whereKey([1, 2])->update(['title' => 'x']);
        });

        $entries = $this->entries(Tag::class);
        $this->assertCount(1, $entries);
        $this->assertSame('2', (string) $entries[0]->objectId);
    }

    #[TestWith(['audit'])]
    #[TestWith(['warn'])]
    public function testAStatementIsNotRunAgainWhenAListenerFails(string $mode): void
    {
        $this->useOptions(['direct_queries' => $mode]);
        $connection = Manager::connection();
        $pdo = $connection->getPdo();
        $connection->setReconnector(static function (Connection $connection) use ($pdo): void {
            $connection->setPdo($pdo);
        });
        $this->provider->getAuditor()->getEventDispatcher()->addListener(DirectQueryEvent::class, static fn (): never => throw new \RuntimeException('Broken pipe'));

        try {
            Post::query()->whereKey(1)->increment('author_id');
            $this->fail('The failure was swallowed.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('Broken pipe', $exception->getMessage());
        }

        $this->assertSame(2, (int) Post::query()->find(1)->author_id);
        $this->assertCount(1, $this->events);
    }

    public function testAnOutcomeIsToldWithoutTheEventsOfTheConnection(): void
    {
        Manager::connection()->unsetEventDispatcher();

        Tag::query()->whereKey(1)->delete();

        $this->assertCount(1, $this->events);
        $this->assertCount(1, $this->entries(Tag::class));
    }

    /**
     * @param class-string<Model> $entity
     */
    #[TestWith([MiskeyedTag::class, 'nope'])]
    #[TestWith([TitledTag::class, 'title'])]
    public function testAKeyThatDoesNotIdentifyTheRows(string $entity, string $key): void
    {
        Manager::schema()->table('tags', static function ($table): void {
            $table->integer('position')->default(0);
        });
        Manager::connection()->getPdo()->exec("UPDATE tags SET title = 'same' WHERE id <= 3");
        $this->provider->getConfiguration()->setEntities([$entity => ['enabled' => true]]);

        // two rows of the same key, then one whose key is also the one of rows left alone
        foreach (['<=', '='] as $operator) {
            try {
                Manager::table('tags')->where('id', $operator, 2)->update(['position' => 1]);
                $this->fail('The statement was not refused.');
            } catch (QueryException $exception) {
                $previous = $exception->getPrevious();
                $this->assertInstanceOf(UnauditableQueryException::class, $previous);
                $this->assertSame('the key of the model ("'.$key.'") does not identify its rows', $previous->reason);
            }
        }

        $this->assertSame(0, Manager::table('tags')->where('position', 1)->count());

        $this->useOptions(['direct_queries_unsupported' => 'log', 'entities' => [$entity => ['enabled' => true]]]);
        foreach (['<=', '='] as $i => $operator) {
            Manager::table('tags')->where('id', $operator, 2)->update(['position' => 2 + $i]);
            $this->assertSame('the key of the model ("'.$key.'") does not identify its rows', $this->logger->records[$i][2]['reason']);
        }

        $this->assertSame([], $this->entries($entity));
        $this->assertSame(1, Manager::table('tags')->where('position', 3)->count());
    }

    public function testAFailureOnAConnectionWithoutTheEventsOfTheModels(): void
    {
        $connection = Manager::connection();
        $this->insertMeanwhile();
        $dispatcher = $connection->getEventDispatcher();
        $this->assertInstanceOf(DispatcherContract::class, $dispatcher);
        // the statements are heard, the transactions are not
        $other = new Dispatcher();
        $other->listen(QueryExecuted::class, static fn (QueryExecuted $event) => $dispatcher->dispatch($event));
        $connection->setEventDispatcher($other);

        try {
            $connection->transaction(static fn () => Tag::query()->where('id', '>', 4)->delete());
            $this->fail('The statement was not refused.');
        } catch (QueryException) {
            // rolled back
        }

        $tag = new Tag(['title' => 'x']);
        $tag->save();
        $this->assertCount(1, $this->entries(Tag::class));
    }

    public function testAnOperatorWithFrom(): void
    {
        $operator = Manager::connection() instanceof MySqlConnection ? '<=>' : 'IS NOT DISTINCT FROM';

        Manager::connection()->update("UPDATE tags SET title = ? WHERE title {$operator} ?", ['x', 'Tag 1']);

        $this->assertCount(1, $this->entries(Tag::class));
    }

    #[TestWith(['throw'])]
    #[TestWith(['log'])]
    public function testAStatementOnTheReadServer(string $unsupported): void
    {
        $this->skipUnless('sqlite');
        $this->useOptions(['direct_queries_unsupported' => $unsupported]);
        $connection = Manager::connection();
        $file = $this->copyDatabase($connection->getPdo());
        $read = new \PDO('sqlite:'.$file);
        $connection->setReadPdo($read);

        try {
            $connection->select("UPDATE tags SET title = 'x' WHERE id = 1");
            $this->assertSame('log', $unsupported);
            $this->assertStringContainsString('read server', $this->logger->records[0][2]['reason']);
        } catch (QueryException $exception) {
            $this->assertSame('throw', $unsupported);
            $this->assertInstanceOf(UnauditableQueryException::class, $exception->getPrevious());
        } finally {
            unlink($file);
        }

        $connection->select('SELECT 1');
        $this->assertNotInstanceOf(WatchedStatement::class, $read->prepare('SELECT 1'));
        $this->assertNotInstanceOf(WatchedStatement::class, $connection->getPdo()->prepare('SELECT 1'));

        $connection->transaction(static fn () => $connection->select("UPDATE tags SET title = 'x' WHERE id = 1 RETURNING id"));
        $connection->setReadPdo(null);
        $this->assertCount(1, $this->entries(Tag::class));
    }

    public function testAStatementThatACallbackMakesImpossibleToAudit(): void
    {
        $this->skipUnless('sqlite');
        Manager::connection()->beforeExecuting(static function (string &$sql): void {
            if (str_starts_with($sql, 'delete')) {
                $sql .= ' RETURNING id';
            }
        });

        try {
            Manager::table('tags')->where('id', 1)->delete();
            $this->fail('The statement was not refused.');
        } catch (QueryException $exception) {
            $this->assertInstanceOf(UnauditableQueryException::class, $exception->getPrevious());
        }

        $this->assertSame(5, Tag::query()->count());
    }

    public function testTheEntriesAreWrittenWithTheTransactionOfTheApplication(): void
    {
        $connection = Manager::connection();
        $connection->beginTransaction();
        Tag::query()->whereKey(1)->update(['title' => 'x']);
        $this->assertSame([], $this->entries(Tag::class));

        $connection->beginTransaction();
        Tag::query()->whereKey(2)->update(['title' => 'x']);
        $connection->rollBack();
        $connection->commit();

        $entries = $this->entries(Tag::class);
        $this->assertCount(1, $entries);
        $this->assertSame('1', (string) $entries[0]->objectId);

        $connection->beginTransaction();
        Tag::query()->whereKey(1)->delete();
        $connection->rollBack();
        $this->assertCount(1, $this->entries(Tag::class));
        $this->assertTrue(Tag::query()->whereKey(1)->exists());
    }

    public function testATransactionBegunWithSql(): void
    {
        $connection = Manager::connection();
        $connection->getPdo()->beginTransaction();
        Tag::query()->whereKey(1)->update(['title' => 'x']);
        $this->assertCount(1, $this->entries(Tag::class));
        $this->assertTrue($connection->getPdo()->inTransaction());

        // a failure does not hold back the changes made after this transaction
        $this->insertMeanwhile();
        $this->deleteLast();
        $connection->getPdo()->rollBack();

        $this->assertSame([], $this->entries(Tag::class));
        $this->assertSame('Tag 1', Tag::query()->find(1)->title);
        Tag::query()->whereKey(1)->delete();
        $this->assertCount(1, $this->entries(Tag::class));
    }

    public function testATestTransaction(): void
    {
        $connection = Manager::connection();
        $manager = new TestTransactionsManager([null]);
        $connection->setTransactionManager($manager);
        $dispatcher = $connection->getEventDispatcher();
        $connection->unsetEventDispatcher();
        $connection->beginTransaction();
        $this->assertInstanceOf(DispatcherContract::class, $dispatcher);
        $connection->setEventDispatcher($dispatcher);

        Tag::query()->whereKey(1)->update(['title' => 'x']);

        $this->assertCount(1, $this->entries(Tag::class));
        $this->assertSame(1, $connection->transactionLevel());

        $connection->rollBack();
        $connection->unsetTransactionManager();
    }

    /**
     * @param \Closure(): mixed $change
     */
    #[DataProvider('provideAStatementThatCannotBeAuditedCases')]
    public function testAStatementThatCannotBeAuditedIsRefused(\Closure $change, string $table, string $reason, ?string $driver = null): void
    {
        $this->skipUnless($driver);

        try {
            $change();
            $this->fail('The statement was not refused.');
        } catch (UnauditableQueryException $exception) {
            $this->assertSame($table, $exception->table);
            $this->assertStringContainsString($reason, $exception->reason);
            $this->assertStringContainsString($exception->reason, $exception->getMessage());
        }

        $this->assertSame(5, Manager::table('tags')->where('title', 'like', 'Tag %')->count());
        $this->assertSame([], $this->events);
        $this->assertSame([], $this->logger->records);
    }

    /**
     * @param \Closure(): mixed $change
     */
    #[DataProvider('provideAStatementThatCannotBeAuditedCases')]
    public function testAStatementThatCannotBeAuditedIsLogged(\Closure $change, string $table, string $reason, ?string $driver = null): void
    {
        $this->skipUnless($driver);
        $this->useOptions(['direct_queries_unsupported' => 'log']);

        $change();

        $this->assertCount(1, $this->logger->records);
        [$level, $message, $context] = $this->logger->records[0];
        $this->assertSame('warning', $level);
        $this->assertSame(self::NOT_AUDITED, $message);
        $this->assertStringContainsString($reason, $context['reason']);
        $this->assertSame($table, $context['table']);
        $this->assertSame([], $this->entries(Tag::class));
        $this->assertCount(1, $this->events);
        $this->assertSame(DirectQueryOutcome::NotAudited, $this->events[0]->outcome);
        $this->assertSame($context['reason'], $this->events[0]->reason);
        $this->assertSame(0, $this->events[0]->changes);
    }

    /**
     * @return iterable<string, array{0: \Closure(): mixed, 1: string, 2: string, 3?: string}>
     */
    public static function provideAStatementThatCannotBeAuditedCases(): iterable
    {
        yield 'unprepared()' => [static fn () => Manager::connection()->unprepared('DELETE FROM tags WHERE id = 1'), 'tags', 'unprepared()'];

        yield 'the key' => [static fn () => Manager::table('tags')->where('id', 1)->update(['id' => 50, 'title' => 'x']), 'tags', 'primary key'];

        yield 'OR REPLACE' => [static fn () => Manager::connection()->update("UPDATE OR REPLACE tags SET title = 'x' WHERE id = 1"), 'tags', 'OR REPLACE', 'sqlite'];

        yield 'RETURNING' => [static fn () => Manager::connection()->select("UPDATE tags SET title = 'x' WHERE id = 1 RETURNING id"), 'tags', 'RETURNING', 'sqlite'];

        yield 'ONLY' => [static fn () => Manager::connection()->update("UPDATE ONLY tags SET title = 'x' WHERE id = 1"), 'tags', 'ONLY', 'pgsql'];

        yield 'several tables' => [static fn () => Manager::connection()->update("UPDATE tags, posts SET tags.title = 'x' WHERE tags.id = posts.id"), 'tags', 'table', 'mysql'];

        yield 'a CTE' => [static fn () => Manager::connection()->update("WITH c AS (SELECT 1 AS id) UPDATE tags SET title = 'x' WHERE id IN (SELECT id FROM c)"), 'tags', 'WITH', 'pgsql'];
    }

    public function testAStatementThatChangesTooManyRowsIsRefused(): void
    {
        $this->useOptions(['direct_queries_max_rows' => 2]);

        Tag::query()->where('id', '<=', 2)->update(['title' => 'x']);
        $this->assertCount(2, $this->entries(Tag::class));

        try {
            Tag::query()->update(['title' => 'y']);
            $this->fail('The statement was not refused.');
        } catch (QueryException $exception) {
            $previous = $exception->getPrevious();
            $this->assertInstanceOf(UnauditableQueryException::class, $previous);
            $this->assertStringContainsString('2 rows', $previous->reason);
        }

        $this->assertSame(0, Tag::query()->where('title', 'y')->count());
        $this->assertSame(0, Manager::connection()->transactionLevel());

        // the statement did not run: the transaction of the application can go on
        Manager::connection()->transaction(static function (): void {
            try {
                Tag::query()->delete();
            } catch (QueryException) {
            }

            Tag::query()->whereKey(5)->delete();
        });
        $this->assertCount(3, $this->entries(Tag::class));
        $this->assertSame(4, Tag::query()->count());
    }

    public function testAStatementThatChangesTooManyRowsIsLogged(): void
    {
        $this->useOptions(['direct_queries_max_rows' => 2, 'direct_queries_unsupported' => 'log']);

        $this->assertSame(5, Tag::query()->update(['title' => 'y']));

        $this->assertSame(5, Tag::query()->where('title', 'y')->count());
        $this->assertSame([], $this->entries(Tag::class));
        $this->assertSame(5, $this->logger->records[0][2]['rows']);
        $this->assertStringContainsString('2 rows', $this->logger->records[0][2]['reason']);
    }

    public function testItsOwnLimitCounts(): void
    {
        $this->skipUnless('mysql');
        $this->useOptions(['direct_queries_max_rows' => 2]);

        Tag::query()->orderByDesc('id')->limit(2)->delete();

        $this->assertSame(['4', '5'], $this->sorted(\array_map(static fn (Entry $entry): string => $entry->objectId, $this->entries(Tag::class))));
    }

    /**
     * A row inserted between the read and the statement stands for the one of another transaction.
     */
    public function testRowsThatStartedToMatchMeanwhile(): void
    {
        $this->useOptions(['direct_queries_unsupported' => 'log']);
        $this->insertMeanwhile();

        Tag::query()->where('id', '>', 4)->delete();

        $this->assertCount(1, $this->entries(Tag::class));
        $this->assertStringContainsString('its other changes are.', $this->logger->records[0][1]);
        $this->assertSame(1, $this->events[0]->changes);
        $this->assertSame(DirectQueryOutcome::NotAudited, $this->events[0]->outcome);
    }

    public function testATransactionWhoseChangesAreNotAllAuditedCannotBeCommitted(): void
    {
        $this->insertMeanwhile();
        $connection = Manager::connection();

        $connection->beginTransaction();
        $this->deleteLast();

        try {
            $connection->commit();
            $this->fail('The transaction was committed.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('cannot be committed', $exception->getMessage());
        }

        $this->assertSame(0, $connection->transactionLevel());
        $this->assertSame(5, Tag::query()->count());

        // rolled back to a savepoint, the statement is no longer in the way
        $this->insertMeanwhile();
        $connection->beginTransaction();
        Tag::query()->whereKey(1)->update(['title' => 'x']);
        $connection->beginTransaction();
        $this->deleteLast();
        $connection->rollBack();
        $connection->commit();
        $this->assertCount(1, $this->entries(Tag::class));

        // outside of a transaction, the statement is rolled back at once
        $this->insertMeanwhile();
        $this->deleteLast();
        $this->assertSame(5, Tag::query()->whereKey([1, 2, 3, 4, 5])->count());
        $this->assertCount(1, $this->entries(Tag::class));
        Tag::query()->whereKey(2)->update(['title' => 'x']);
        $this->assertCount(2, $this->entries(Tag::class));
    }

    public function testTheChangeIsRolledBackWhenItsEntryCannotBeWritten(): void
    {
        $this->provider->getAuditor()->getEventDispatcher()->addListener(LifecycleEvent::class, static fn (): never => throw new \RuntimeException('no'));

        try {
            Tag::query()->whereKey(1)->delete();
            $this->fail('The failure was swallowed.');
        } catch (QueryException $exception) {
            $this->assertSame('no', $exception->getPrevious()?->getMessage());
        }

        $this->assertSame(5, Tag::query()->count());
        $this->assertSame(0, Manager::connection()->transactionLevel());
        $this->assertSame([], $this->events);
    }

    public function testAStatementRunAgainOnANewConnectionIsAudited(): void
    {
        $connection = Manager::connection();
        $pdo = $connection->getPdo();
        $connection->setReconnector(static function (Connection $connection) use ($pdo): void {
            $connection->setPdo($pdo);
            $connection->getEventDispatcher()->dispatch(new ConnectionEstablished($connection));
        });
        $lost = true;
        $this->provider->getAuditor()->getEventDispatcher()->addListener(LifecycleEvent::class, static function () use (&$lost): void {
            if ($lost) {
                $lost = false;

                throw new \RuntimeException('server has gone away');
            }
        });

        Tag::query()->whereKey(1)->delete();

        $this->assertFalse($lost);
        $this->assertCount(1, $this->entries(Tag::class));
        $this->assertSame([], $this->logger->records);
        $this->assertSame(4, Tag::query()->count());
    }

    #[TestWith(['throw', false])]
    #[TestWith(['log', true])]
    public function testAStatementThatRanUnwatchedInATransaction(string $unsupported, bool $isCommitted): void
    {
        $this->useOptions(['direct_queries_unsupported' => $unsupported]);
        Manager::connection()->beforeExecuting(static function (string &$sql): void {
            if (str_starts_with($sql, 'delete')) {
                $sql = str_replace('tags', 'authors', $sql);
            }
        });
        Manager::connection()->beginTransaction();

        try {
            Manager::table('tags')->where('id', 1)->delete();
            $this->assertTrue($isCommitted);
        } catch (UnauditableQueryException) {
            $this->assertFalse($isCommitted);
        }

        try {
            Manager::connection()->commit();
        } catch (\RuntimeException) {
            $this->assertFalse($isCommitted);
        }

        $this->assertSame($isCommitted ? 4 : 5, Manager::connection()->getPdo()->query('SELECT COUNT(*) FROM authors')->fetchColumn());
        $this->assertCount($isCommitted ? 1 : 0, $this->logger->records);
    }

    public function testAReturningClauseInATransaction(): void
    {
        if ('mysql' === Manager::connection()->getDriverName()) {
            $this->markTestSkipped('MySQL has no RETURNING clause.');
        }

        Manager::connection()->transaction(function (): void {
            $rows = Manager::connection()->select('DELETE FROM tags WHERE id <= 2 RETURNING id');
            $this->assertCount(2, $rows);
        });

        $this->assertCount(2, $this->entries(Tag::class));
    }

    public function testTheMostDemandingModelOfATableWins(): void
    {
        $this->useOptions(['direct_queries' => 'warn', 'entities' => [
            Author::class => ['enabled' => true],
            Tag::class => ['enabled' => true, 'direct_queries' => 'audit'],
            Post::class => ['enabled' => true, 'direct_queries' => 'ignore'],
        ]]);

        Tag::query()->whereKey(1)->delete();
        Post::query()->whereKey(1)->delete();
        $this->assertCount(1, $this->entries(Tag::class));
        $this->assertSame([], $this->entries(Post::class));
        $this->assertSame([], $this->logger->records);

        Author::query()->whereKey(1)->delete();
        $this->assertCount(1, $this->logger->records);
        $this->assertSame([DirectQueryOutcome::Audited, DirectQueryOutcome::Reported], \array_map(static fn (DirectQueryEvent $event): DirectQueryOutcome => $event->outcome, $this->events));
    }

    public function testTheAttributeOfAModel(): void
    {
        $this->useOptions(['direct_queries' => 'ignore', 'entities' => [AuditedTag::class => ['enabled' => true, 'direct_queries' => null]]]);
        $this->assertSame('audit', $this->provider->getConfiguration()->getDirectQueries(AuditedTag::class));

        Manager::table('tags')->where('id', 1)->delete();
        $this->assertCount(1, $this->entries(AuditedTag::class));

        $explicit = new Configuration(['direct_queries' => 'warn', 'entities' => [AuditedTag::class => ['direct_queries' => 'ignore'], Tag::class => []]]);
        $this->assertSame('ignore', $explicit->getDirectQueries(AuditedTag::class));
        $this->assertSame('warn', $explicit->getDirectQueries(Tag::class));
        $this->assertSame('warn', $explicit->getDirectQueries());
    }

    public function testTheOptionsAreChecked(): void
    {
        $configuration = new Configuration([]);
        $this->assertSame(1_000, $configuration->getDirectQueriesMaxRows());
        $this->assertSame('throw', $configuration->getDirectQueriesUnsupported());

        foreach ([['direct_queries_max_rows' => 0], ['direct_queries_max_rows' => '10'], ['direct_queries_unsupported' => 'ignore']] as $options) {
            try {
                new Configuration($options);
                $this->fail('The option was accepted.');
            } catch (InvalidOptionsException $exception) {
                $this->assertStringContainsString((string) array_key_first($options), $exception->getMessage());
            }
        }
    }

    public function testAPersistentConnection(): void
    {
        $connection = Manager::connection();
        $pdo = $connection->getPdo();
        $connection->setPdo(new \PDO('sqlite::memory:', options: [\PDO::ATTR_PERSISTENT => true]));

        try {
            $this->expectUnsupported('persistent', static fn () => Tag::query()->whereKey(1)->delete());
        } finally {
            $connection->setPdo($pdo);
        }
    }

    public function testAModelWithoutKeyAndAnotherDriver(): void
    {
        $this->provider->getConfiguration()->setEntities([KeylessTag::class => ['enabled' => true]]);
        $this->expectUnsupported('no single primary key', static fn () => KeylessTag::query()->where('id', 1)->delete());

        $this->provider->getConfiguration()->setEntities([Tag::class => ['enabled' => true]]);
        $connection = new SQLiteConnection(new \PDO('sqlite::memory:'), '', '', ['driver' => 'sqlsrv', 'name' => 'default']);
        $connection->setEventDispatcher(Manager::connection()->getEventDispatcher());
        $connection->getEventDispatcher()->dispatch(new ConnectionEstablished($connection));
        $this->expectUnsupported('"sqlsrv"', static fn () => $connection->table('tags')->delete());
    }

    public function testTheChainOfTheEntriesIsKept(): void
    {
        $this->useOptions(['integrity' => true]);
        $this->provider->getConfiguration()->getEntities();
        $this->setupAuditSchemas();

        Tag::query()->update(['title' => 'x']);
        Tag::query()->whereKey(1)->delete();

        $rows = Manager::table('tags_audit')->orderBy('id')->get(['hash', 'previous_hash'])->all();
        $this->assertCount(6, $rows);
        for ($i = 1; $i < 6; ++$i) {
            $this->assertSame($rows[$i - 1]->hash, $rows[$i]->previous_hash);
        }
    }

    /**
     * @param \Closure(): mixed $change
     */
    private function expectUnsupported(string $reason, \Closure $change): void
    {
        try {
            $change();
            $this->fail('The statement was not refused.');
        } catch (UnauditableQueryException $exception) {
            $this->assertStringContainsString($reason, $exception->reason);
        }
    }

    private function copyDatabase(\PDO $pdo): string
    {
        $file = (string) tempnam(sys_get_temp_dir(), 'auditor');
        $pdo->exec("VACUUM INTO '{$file}'");

        return $file;
    }

    private function deleteLast(): void
    {
        try {
            Tag::query()->where('id', '>', 4)->delete();
            $this->fail('The statement was not refused.');
        } catch (QueryException $exception) {
            $this->assertInstanceOf(UnauditableQueryException::class, $exception->getPrevious());
        }
    }

    /**
     * Inserts a tag once, between the reading of the rows of a direct statement and its execution.
     */
    private function insertMeanwhile(): void
    {
        $inserted = false;
        Manager::connection()->beforeExecuting(static function (string $sql) use (&$inserted): void {
            // the reading of the rows is the only SELECT … > …
            if (!$inserted && 1 === preg_match('~^SELECT \* FROM .*tags.* WHERE .*>~i', $sql) && !str_contains($sql, 'limit 1')) {
                $inserted = true;
                Manager::connection()->getEventDispatcher()->listen(QueryExecuted::class, static function ($event) use (&$inserted, $sql): void {
                    if (true === $inserted && $event->sql === $sql) {
                        $inserted = null;
                        $event->connection->getPdo()->exec("INSERT INTO tags (title) VALUES ('phantom')");
                    }
                });
            }
        });
    }

    private function skipUnless(?string $driver): void
    {
        $actual = Manager::connection()->getDriverName();
        if (null !== $driver && $actual !== $driver && ('mysql' !== $driver || 'mariadb' !== $actual)) {
            $this->markTestSkipped(\sprintf('For %s only.', $driver));
        }
    }

    /**
     * @param class-string<Model> $entity
     *
     * @return list<Entry>
     */
    private function entries(string $entity): array
    {
        return new Reader($this->provider)->createQuery($entity, ['page_size' => null])->execute();
    }

    private function sorted(array $values): array
    {
        array_is_list($values) ? sort($values) : array_walk($values, static fn (array &$value): true => ksort($value));

        return $values;
    }

    private function createAndInitEloquentProvider(): void
    {
        $this->useOptions([]);
    }

    /**
     * @param array<string, mixed> $options
     */
    private function useOptions(array $options): void
    {
        $entities = isset($this->provider) ? $this->provider->getConfiguration()->getEntities() : [];
        $this->events = [];
        $this->logger = new MemoryLogger();
        $this->provider = $this->createEloquentProvider(new Configuration($options + ['direct_queries' => 'audit']));
        if (!isset($options['entities'])) {
            $this->provider->getConfiguration()->setEntities($entities);
        }

        $this->provider->setLogger($this->logger);
        $this->provider->getAuditor()->getEventDispatcher()->addListener(DirectQueryEvent::class, function (DirectQueryEvent $event): void {
            $this->events[] = $event;
        });
    }

    private function setupEntities(): void
    {
        $statements = Manager::connection();
        for ($i = 1; $i <= 5; ++$i) {
            $statements->getPdo()->exec("INSERT INTO authors (fullname, email) VALUES ('Author {$i}', 'a{$i}@example.com')");
            $statements->getPdo()->exec("INSERT INTO tags (title) VALUES ('Tag {$i}')");
        }

        for ($i = 1; $i <= 4; ++$i) {
            $statements->getPdo()->exec("INSERT INTO posts (title, body, author_id) VALUES ('Post {$i}', 'x', 1)");
        }

        foreach ([1, 3, 3] as $post) {
            $statements->getPdo()->exec("INSERT INTO comments (body, author, post_id) VALUES ('x', 'y', {$post})");
        }
    }
}
