<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Eloquent\Tests\Auditing\DirectQuery;

use DH\Auditor\Exception\InvalidArgumentException;
use DH\Auditor\Provider\Eloquent\Auditing\DirectQuery\WatchedStatement;
use DH\Auditor\Provider\Eloquent\Configuration;
use DH\Auditor\Provider\Eloquent\EloquentProvider;
use DH\Auditor\Provider\Eloquent\Service\AuditingService;
use DH\Auditor\Provider\Eloquent\Tests\Fixtures\DirectQuery\ApplicationStatement;
use DH\Auditor\Provider\Eloquent\Tests\Fixtures\DirectQuery\ElsewhereTag;
use DH\Auditor\Provider\Eloquent\Tests\Fixtures\DirectQuery\TimestampedTag;
use DH\Auditor\Provider\Eloquent\Tests\Fixtures\MemoryLogger;
use DH\Auditor\Provider\Eloquent\Tests\Fixtures\Model\Comment;
use DH\Auditor\Provider\Eloquent\Tests\Fixtures\Model\Post;
use DH\Auditor\Provider\Eloquent\Tests\Fixtures\Model\PostTagPivot;
use DH\Auditor\Provider\Eloquent\Tests\Fixtures\Model\Tag;
use DH\Auditor\Provider\Eloquent\Tests\Traits\Schema\BlogSchemaSetupTrait;
use Illuminate\Database\Capsule\Manager;
use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionResolver;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Events\ConnectionEstablished;
use Illuminate\Database\MySqlConnection;
use Illuminate\Database\QueryException;
use Illuminate\Database\SQLiteConnection;
use Illuminate\Events\Dispatcher;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[Small]
final class DirectQueryAuditorTest extends TestCase
{
    use BlogSchemaSetupTrait;

    private const string MESSAGE = 'A direct {type} statement on "{table}" changed rows of {entities} without model event: its changes are not audited.';

    private MemoryLogger $logger;

    /**
     * @param \Closure(): mixed $change
     */
    #[DataProvider('provideADirectQueryIsReportedCases')]
    public function testADirectQueryIsReported(\Closure $change, string $type, string $table, string $entity, ?int $rows): void
    {
        $change();

        $this->assertCount(1, $this->logger->records);
        [$level, $message, $context] = $this->logger->records[0];
        $this->assertSame('warning', $level);
        $this->assertSame(self::MESSAGE, $message);
        $this->assertSame($type, $context['type']);
        $this->assertSame($table, $context['table']);
        $this->assertSame($entity, $context['entities']);
        $this->assertSame($rows, $context['rows']);
        $this->assertArrayHasKey('sql', $context);
    }

    /**
     * @return iterable<string, array{\Closure(): mixed, string, string, string, ?int}>
     */
    public static function provideADirectQueryIsReportedCases(): iterable
    {
        yield 'update of an Eloquent query' => [static fn () => Post::query()->where('id', '<=', 2)->update(['title' => 'x']), 'UPDATE', 'posts', Post::class, 2];

        yield 'soft delete of an Eloquent query' => [static fn () => Post::query()->where('id', 1)->delete(), 'UPDATE', 'posts', Post::class, 1];

        yield 'force delete of an Eloquent query' => [static fn () => Post::query()->where('id', 1)->forceDelete(), 'DELETE', 'posts', Post::class, 1];

        yield 'update of a relation' => [static fn () => Post::query()->find(3)->comments()->update(['author' => 'x']), 'UPDATE', 'comments', Comment::class, 2];

        yield 'increment of a query' => [static fn () => Post::query()->where('id', 1)->increment('author_id'), 'UPDATE', 'posts', Post::class, 1];

        yield 'increment of a model never saved' => [static fn () => self::invoke(new Post(), 'increment', 'author_id'), 'UPDATE', 'posts', Post::class, 4];

        yield 'query builder' => [static fn () => Manager::table('tags')->where('id', 1)->delete(), 'DELETE', 'tags', Tag::class, 1];

        yield 'raw SQL' => [static fn () => Manager::connection()->update("UPDATE tags SET title = 'x' WHERE id = ?", [1]), 'UPDATE', 'tags', Tag::class, 1];

        yield 'raw SQL run by statement()' => [static fn () => Manager::connection()->statement('DELETE FROM tags WHERE id = 1'), 'DELETE', 'tags', Tag::class, 1];

        yield 'raw SQL with an alias and a database' => [static fn () => Manager::connection()->update('UPDATE '.self::qualifier().'.tags AS t SET title = ? WHERE t.id = ?', ['x', 1]), 'UPDATE', self::qualifier().'.tags', Tag::class, 1];

        yield 'saveQuietly()' => [static fn () => Tag::query()->find(1)->fill([])->forceFill(['title' => 'x'])->saveQuietly(), 'UPDATE', 'tags', Tag::class, 1];

        yield 'deleteQuietly()' => [static fn () => Tag::query()->find(1)->deleteQuietly(), 'DELETE', 'tags', Tag::class, 1];

        yield 'withoutEvents()' => [static fn () => Tag::withoutEvents(static fn () => Tag::query()->find(1)->delete()), 'DELETE', 'tags', Tag::class, 1];

        yield 'insert()' => [static fn () => Manager::table('tags')->insert([['title' => 'x'], ['title' => 'y']]), 'INSERT', 'tags', Tag::class, 2];

        yield 'insertGetId()' => [static fn () => Tag::query()->insertGetId(['title' => 'x']), 'INSERT', 'tags', Tag::class, 1];

        yield 'insertUsing()' => [static fn () => Tag::query()->insertUsing(['title'], Manager::table('tags')->select('title')), 'INSERT', 'tags', Tag::class, 5];

        yield 'upsert()' => [static fn () => Tag::query()->upsert([['id' => 1, 'title' => 'x'], ['id' => 50, 'title' => 'y']], ['id'], ['title']), 'INSERT', 'tags', Tag::class, null];

        yield 'a new model saved quietly' => [static fn () => new Tag()->forceFill(['title' => 'x'])->saveQuietly(), 'INSERT', 'tags', Tag::class, 1];

        yield 'unprepared()' => [static fn () => Manager::connection()->unprepared('DELETE FROM tags WHERE id = 1'), 'DELETE', 'tags', Tag::class, null];

        yield 'a statement that is not read' => [static fn () => Manager::connection()->update(
            // MariaDB has no UPDATE with a CTE
            Manager::connection() instanceof MySqlConnection
                ? "UPDATE tags, (SELECT 1 AS id) AS c SET title = 'x' WHERE tags.id = c.id"
                : "WITH c AS (SELECT 1 AS id) UPDATE tags SET title = 'x' WHERE id IN (SELECT id FROM c)",
        ), 'UPDATE', 'tags', Tag::class, null];
    }

    /**
     * @param \Closure(): mixed $change
     */
    #[DataProvider('provideAStatementLeftAloneCases')]
    public function testAStatementLeftAlone(\Closure $change): void
    {
        $change();

        $this->assertSame([], $this->logger->records);
    }

    /**
     * @return iterable<string, array{\Closure(): mixed}>
     */
    public static function provideAStatementLeftAloneCases(): iterable
    {
        yield 'model created, updated, deleted' => [static function (): void {
            $tag = new Tag();
            $tag->title = 'x';
            $tag->save();
            $tag->title = 'y';
            $tag->save();
            $tag->delete();
        }];

        yield 'model soft deleted, restored, force deleted' => [static function (): void {
            $post = Post::query()->find(1);
            $post->delete();
            $post->restore();
            $post->forceDelete();
        }];

        yield 'model incremented' => [static fn () => self::invoke(Post::query()->find(1), 'increment', 'author_id')];

        yield 'several columns of a model incremented' => [static fn () => method_exists(Model::class, 'incrementOrDecrementEach') ? self::invoke(Post::query()->find(1), 'incrementEach', ['author_id' => 1]) : null];

        yield 'no row changed' => [static fn () => Post::query()->where('id', 99)->update(['title' => 'x'])];

        yield 'no row changed by statement()' => [static fn () => Manager::connection()->statement('DELETE FROM tags WHERE id = 99')];

        yield 'pivot' => [static function (): void {
            $post = Post::query()->find(1);
            $post->tags()->attach(5);
            $post->tags()->detach(5);
        }];

        yield 'join table' => [static function (): void {
            Manager::table('post_tag')->insert(['post_id' => 1, 'tag_id' => 5]);
            Manager::table('post_tag')->where('post_id', 1)->delete();
        }];

        yield 'table that is not audited' => [static fn () => Manager::table('posts_audit')->where('id', 1)->delete()];

        yield 'insert that adds no row' => [static fn () => Manager::table('tags')->insertUsing(['title'], Manager::table('tags')->select('title')->where('id', 99))];

        yield 'insert into a table that is not audited' => [static fn () => Manager::table('post_tag')->insert(\array_map(static fn (int $i): array => ['post_id' => 1, 'tag_id' => $i], range(1, 1_000)))];

        yield 'insert that reads an audited table' => [static fn () => Manager::connection() instanceof MySqlConnection ? null : Manager::connection()->insert('WITH t AS (SELECT id FROM tags) INSERT INTO post_tag (post_id, tag_id) SELECT 1, id FROM t')];

        yield 'saveOrIgnore()' => [static fn () => method_exists(Model::class, 'saveOrIgnore') && !Manager::connection() instanceof MySqlConnection ? new Tag()->forceFill(['title' => 'x'])->saveOrIgnore() : null];

        yield 'select' => [static fn () => Manager::table('tags')->get()];

        yield 'pretend()' => [static fn () => Manager::connection()->pretend(static fn () => Manager::table('tags')->delete())];
    }

    public function testAModelThatRefreshesColumnsIsLeftAlone(): void
    {
        // Laravel 13.50 reads them with the RETURNING clause of its UPDATE, where there is one
        $model = new class extends Tag {
            protected array $refreshes = ['title'];
        };
        $this->provider->getConfiguration()->setEntities([$model::class => []]);

        $tag = $model->newQuery()->find(1);
        $this->assertInstanceOf(Tag::class, $tag);
        $tag->title = 'x';
        $tag->save();

        $this->assertSame([], $this->logger->records);
        $this->assertSame('x', Tag::query()->find(1)?->title);
        $this->assertSame(1, Manager::table('tags_audit')->where('type', 'update')->count());
    }

    public function testAModelSavedThroughAnotherMethodOfEloquentIsLeftAlone(): void
    {
        // a method the auditor does not know, as a new version of Laravel may add
        $model = new class extends Tag {
            protected function performDeleteOnModel(): void
            {
                $this->forwardCallTo($this->newModelQuery()->whereKey($this->getKey()), 'delete', []);
                $this->exists = false;
            }
        };
        $this->provider->getConfiguration()->setEntities([$model::class => []]);

        $model->newQuery()->find(1)?->delete();

        $this->assertSame([], $this->logger->records);
        $this->assertNull(Tag::query()->find(1));
    }

    public function testADirectQueryOfAMethodOfTheModelIsReported(): void
    {
        $model = new class extends Tag {
            protected function setKeysForSaveQuery($query)
            {
                Manager::table('tags')->where('id', 2)->update(['title' => 'other']);

                return parent::setKeysForSaveQuery($query);
            }
        };
        $this->provider->getConfiguration()->setEntities([$model::class => []]);

        $tag = $model->newQuery()->find(1);
        $this->assertInstanceOf(Tag::class, $tag);
        $tag->title = 'x';
        $tag->save();

        $this->assertCount(1, $this->logger->records);
        $this->assertSame(1, $this->logger->records[0][2]['rows']);
    }

    public function testADirectQueryForwardedByAModelIsReported(): void
    {
        self::invoke(Tag::query()->find(1), 'insert', ['title' => 'x']);

        $this->assertCount(1, $this->logger->records);
        $this->assertSame('INSERT', $this->logger->records[0][2]['type']);
    }

    public function testADirectQueryOfAListenerOfTheModelIsReported(): void
    {
        // it runs between the events of the model, which only tell the change of the model
        Post::updating(static function (Post $post): void {
            $post->newQuery()->where('id', '<>', $post->id)->update(['title' => 'other']);
        });

        $post = Post::query()->find(1);
        $post->title = 'x';
        $this->assertInstanceOf(Post::class, $post);
        $post->save();

        $this->assertCount(1, $this->logger->records);
        $this->assertSame(3, $this->logger->records[0][2]['rows']);
    }

    public function testAModelIsAuditedWhenAnObserverAnswersUpdating(): void
    {
        // the event does not reach the auditor, which hears "updated" and records the change then
        Post::updating(static fn (): bool => true);

        $post = Post::query()->find(1);
        $post->title = 'x';
        $this->assertInstanceOf(Post::class, $post);
        $post->save();

        $this->assertSame([], $this->logger->records);
    }

    public function testTheLiteralsAndTheBindingsAreNotLogged(): void
    {
        Manager::connection()->update("UPDATE tags SET title = 'secret' WHERE id = ?", [1]);

        $this->assertSame('UPDATE tags SET title = ? WHERE id = ?', $this->logger->records[0][2]['sql']);
    }

    public function testDisabledAuditing(): void
    {
        $this->provider->getConfiguration()->disableAuditFor(Tag::class);
        Manager::table('tags')->where('id', 1)->delete();
        $this->assertSame([], $this->logger->records);

        $this->provider->getConfiguration()->enableAuditFor(Tag::class);
        $this->provider->getAuditor()->getConfiguration()->disable();
        Manager::table('tags')->where('id', 2)->delete();
        $this->assertSame([], $this->logger->records);

        $this->provider->getAuditor()->getConfiguration()->enable();
        Manager::table('tags')->where('id', 3)->delete();
        $this->assertCount(1, $this->logger->records);
    }

    public function testAnUpdateOfIgnoredColumnsIsLeftAlone(): void
    {
        $this->provider->getConfiguration()->setEntities([
            Post::class => ['ignored_columns' => ['Title']],
            Tag::class => ['audited_columns' => ['ID']],
        ]);

        Post::query()->where('id', 1)->update(['title' => 'x']);
        Tag::query()->where('id', 1)->update(['title' => 'x']);
        $this->assertSame([], $this->logger->records, 'Saved by a model, these changes would give no entry.');

        Post::query()->where('id', 1)->update(['title' => 'y', 'body' => 'y']);
        Tag::query()->where('id', 1)->update(['id' => 10]);
        $this->assertCount(2, $this->logger->records);

        $this->provider->getConfiguration()->setEntities([Post::class => ['ignored_columns' => ['deleted_at']]]);
        Post::query()->where('id', 1)->delete();
        $this->assertCount(3, $this->logger->records, 'A soft delete is a removal, whatever the ignored columns.');
    }

    public function testTheUpdateDateSetByLaravelDoesNotCount(): void
    {
        Manager::schema()->table('tags', static function ($table): void {
            $table->dateTime('updated_at')->nullable();
        });
        $this->provider->getConfiguration()->setEntities([TimestampedTag::class => ['ignored_columns' => ['title']]]);

        TimestampedTag::query()->where('id', 1)->update(['title' => 'x']);
        $this->assertSame([], $this->logger->records);

        TimestampedTag::query()->where('id', 1)->update(['updated_at' => '2026-01-01 00:00:00']);
        $this->assertCount(1, $this->logger->records, 'Alone, it is a change, as with touch().');
    }

    public function testModelsSharingATable(): void
    {
        $this->provider->getConfiguration()->setEntities([Tag::class => [], TimestampedTag::class => []]);

        Manager::table('tags')->where('id', 1)->delete();
        $this->assertSame(Tag::class.', '.TimestampedTag::class, $this->logger->records[0][2]['entities']);

        TimestampedTag::query()->where('id', 2)->delete();
        $this->assertSame(TimestampedTag::class, $this->logger->records[1][2]['entities'], 'The query tells its model.');

        $this->provider->getConfiguration()->disableAuditFor(TimestampedTag::class);
        TimestampedTag::query()->where('id', 3)->delete();
        $this->assertSame(Tag::class, $this->logger->records[2][2]['entities'], 'Not audited, but its table is the one of an audited model.');

        // saved with its events, that no entry follows
        TimestampedTag::query()->find(4)->delete();
        $this->assertSame(Tag::class, $this->logger->records[3][2]['entities']);

        $this->provider->getConfiguration()->setEntities([Post::class => []]);
        TimestampedTag::query()->where('id', 5)->delete();
        $this->assertCount(4, $this->logger->records);
    }

    public function testAPivotIsNotWatched(): void
    {
        $this->provider->getConfiguration()->setEntities([PostTagPivot::class => [], Tag::class => []]);

        Manager::table('post_tag')->insert(['post_id' => 1, 'tag_id' => 5]);
        $this->assertSame(1, PostTagPivot::query()->where('post_id', 1)->delete());
        $this->assertSame([], $this->logger->records);

        Manager::table('tags')->where('id', 1)->delete();
        $this->assertSame(Tag::class, $this->logger->records[0][2]['entities']);
    }

    public function testAStatementChangedByACallbackOfTheApplication(): void
    {
        Manager::connection()->beforeExecuting(static function (string &$sql): void {
            $sql = '/* before */ '.$sql.' /* after */';
        });
        Manager::table('tags')->where('id', 1)->delete();
        $this->assertSame(1, $this->logger->records[0][2]['rows'], 'A comment changes nothing.');

        Manager::connection()->beforeExecuting(static function (string &$sql): void {
            $sql = str_replace('delete', 'DELETE', $sql);
        });
        Manager::table('tags')->where('id', 2)->delete();
        $this->assertCount(2, $this->logger->records);
        $this->assertNull($this->logger->records[1][2]['rows']);
    }

    public function testAPersistentConnection(): void
    {
        $connection = $this->addConnection('elsewhere');
        $connection->setPdo(new \PDO('sqlite::memory:', options: [\PDO::ATTR_PERSISTENT => true, \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]));
        $this->provider->getConfiguration()->setEntities([ElsewhereTag::class => []]);
        Model::getEventDispatcher()->dispatch(new ConnectionEstablished($connection));

        $connection->statement('DROP TABLE IF EXISTS tags');
        $connection->statement('CREATE TABLE tags (id INTEGER PRIMARY KEY, title VARCHAR(255))');
        $connection->table('tags')->where('id', 1)->delete();

        $this->assertCount(1, $this->logger->records);
        $this->assertNull($this->logger->records[0][2]['rows']);
    }

    public function testTheTablePrefixOfTheConnection(): void
    {
        $connection = Manager::connection();
        $connection->statement('CREATE TABLE pre_tags (id INTEGER PRIMARY KEY, title VARCHAR(255))');
        $connection->insert("INSERT INTO pre_tags (id, title) VALUES (1, 'x')");
        $connection->update('UPDATE tags SET title = title WHERE id = 99');
        $connection->setTablePrefix('pre_');

        Manager::table('tags')->where('id', 1)->update(['title' => 'y']);
        $connection->update("UPDATE tags SET title = 'y' WHERE id = 1");
        $connection->setTablePrefix('');

        $this->assertCount(1, $this->logger->records);
        $this->assertSame('pre_tags', $this->logger->records[0][2]['table']);
    }

    public function testAModelOfAnotherConnection(): void
    {
        $this->provider->getConfiguration()->setEntities([ElsewhereTag::class => []]);

        Manager::table('tags')->where('id', 1)->delete();
        $this->assertSame([], $this->logger->records, 'The table of the same name on this connection is another one.');

        ElsewhereTag::on('default')->where('id', 2)->delete();
        $this->assertCount(1, $this->logger->records, 'Its own query says which table it is.');
    }

    public function testAConnectionEstablishedLaterIsWatched(): void
    {
        $this->provider->getConfiguration()->setEntities([ElsewhereTag::class => []]);
        $manager = Manager::connection()->getName();
        $this->assertSame('default', $manager);

        $connection = $this->addConnection('elsewhere');
        Model::getEventDispatcher()->dispatch(new ConnectionEstablished($connection));
        Model::getEventDispatcher()->dispatch(new ConnectionEstablished($connection));
        $connection->statement('CREATE TABLE tags (id INTEGER PRIMARY KEY, title VARCHAR(255))');
        $connection->getPdo()->exec("INSERT INTO tags (id, title) VALUES (1, 'x')");
        $connection->table('tags')->where('id', 1)->delete();

        $this->assertCount(1, $this->logger->records);
    }

    public function testAConnectionClosedByTheApplicationIsOpenedAgain(): void
    {
        $connection = $this->addConnection('elsewhere');
        $this->provider->getConfiguration()->setEntities([ElsewhereTag::class => []]);
        Model::getEventDispatcher()->dispatch(new ConnectionEstablished($connection));
        $connection->setReconnector(static function (Connection $connection): void {
            $connection->setPdo(new \PDO('sqlite::memory:', options: [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]));
            $connection->getPdo()->exec('CREATE TABLE tags (id INTEGER PRIMARY KEY); INSERT INTO tags (id) VALUES (1)');
        });

        $connection->disconnect();
        $this->assertSame(1, $connection->table('tags')->where('id', 1)->delete());
        $this->assertSame(1, $this->logger->records[0][2]['rows']);
    }

    public function testAStatementRunAgainOnANewConnection(): void
    {
        $connection = $this->addConnection('elsewhere');
        $this->provider->getConfiguration()->setEntities([ElsewhereTag::class => []]);
        Model::getEventDispatcher()->dispatch(new ConnectionEstablished($connection));
        $connection->statement('CREATE TABLE tags (id INTEGER PRIMARY KEY)');
        // Laravel tells a lost connection by its message
        $connection->getPdo()->sqliteCreateFunction('lose', static fn (): never => throw new \PDOException('server has gone away'));
        $connection->setReconnector(static function (Connection $connection): void {
            $connection->setPdo(new \PDO('sqlite::memory:', options: [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]));
            $connection->getPdo()->sqliteCreateFunction('lose', static fn (): int => 1);
            $connection->getPdo()->exec('CREATE TABLE tags (id INTEGER PRIMARY KEY); INSERT INTO tags (id) VALUES (1)');
        });
        $connection->getPdo()->exec('INSERT INTO tags (id) VALUES (1)');

        $this->assertSame(1, $connection->delete('DELETE FROM tags WHERE id = lose()'));
        $this->assertCount(1, $this->logger->records);
        $this->assertNull($this->logger->records[0][2]['rows']);
    }

    public function testAReturningClause(): void
    {
        $connection = Manager::connection();
        if ($connection instanceof MySqlConnection && !$connection->isMaria()) {
            $this->markTestSkipped('MySQL has no RETURNING clause.');
        }

        $this->assertCount(1, $connection->select('DELETE FROM tags WHERE id = 1 RETURNING id'));
        $this->assertCount(1, $this->logger->records);
        $this->assertSame('sqlite' === $connection->getDriverName() ? null : 1, $this->logger->records[0][2]['rows']);
    }

    public function testEveryTableOfAStatementIsLookedAt(): void
    {
        $this->provider->getConfiguration()->setEntities([
            Tag::class => ['direct_queries' => 'ignore'],
            Post::class => [],
        ]);

        Manager::connection()->unprepared('DELETE FROM tags WHERE id = 1; DELETE FROM posts WHERE id = 2');
        $this->assertCount(1, $this->logger->records);
        $this->assertSame(Post::class, $this->logger->records[0][2]['entities']);
        $this->assertSame('posts', $this->logger->records[0][2]['table']);
    }

    public function testTheConnectionOfASecondAuditingServiceIsWatched(): void
    {
        $connection = new SQLiteConnection(new \PDO('sqlite::memory:'));
        $this->provider->registerAuditingService(new AuditingService('second', $connection));

        $this->assertCount(1, $this->callbacksOf($connection));
    }

    public function testAModelOnOneOfTheServersOfAConnection(): void
    {
        $model = new class extends Tag {
            protected $table = 'tags';

            protected $connection = 'default::write';
        };
        $this->provider->getConfiguration()->setEntities([$model::class => []]);

        Manager::table('tags')->where('id', 1)->delete();
        $this->assertCount(1, $this->logger->records);
    }

    public function testAConnectionWithoutName(): void
    {
        $previous = Model::getConnectionResolver();
        $connection = new SQLiteConnection(new \PDO('sqlite::memory:'));
        $connection->statement('CREATE TABLE tags (id INTEGER PRIMARY KEY)');
        $connection->getPdo()->exec('INSERT INTO tags (id) VALUES (1)');
        $other = new SQLiteConnection(new \PDO('sqlite::memory:'));
        $resolver = new ConnectionResolver(['main' => $connection, 'elsewhere' => $other]);
        $resolver->setDefaultConnection('main');
        $this->provider->getConfiguration()->setEntities([Tag::class => [], ElsewhereTag::class => []]);

        try {
            Model::setConnectionResolver($resolver);
            $this->provider->registerAuditingService(new AuditingService('second', $connection));
            $connection->table('tags')->where('id', 1)->delete();
        } finally {
            Model::setConnectionResolver($previous);
        }

        $this->assertCount(1, $this->logger->records);
        $this->assertSame(Tag::class, $this->logger->records[0][2]['entities']);
    }

    public function testAProviderBuiltAgainReplacesThePreviousOne(): void
    {
        $previous = $this->provider;
        $dispatcher = new Dispatcher();
        Model::setEventDispatcher($dispatcher);
        Manager::connection()->setEventDispatcher($dispatcher);

        $logger = new MemoryLogger();
        $provider = $this->createEloquentProvider(new Configuration(['direct_queries' => 'warn', 'entities' => [Tag::class => []]]));
        $provider->setLogger($logger);
        // a second auditing service listens to the same models
        $provider->registerAuditingService(new AuditingService('second', Manager::connection()));

        Manager::table('tags')->where('id', 1)->delete();
        Manager::connection()->unprepared('DELETE FROM tags WHERE id = 2');
        $this->assertCount(2, $logger->records);
        $this->assertSame([], $this->logger->records);
        $this->assertNotSame($previous, $provider);
        $this->assertCount(1, $this->callbacksOf(Manager::connection()), 'The callback of a connection is added once.');
    }

    public function testAStatementThatFailsIsNotReported(): void
    {
        foreach (['UPDATE tags SET nope = 1 WHERE id = 1', 'UPDATE tags SET id = 2 WHERE id = 1'] as $sql) {
            try {
                Manager::connection()->update($sql);
                $this->fail('The statement fails.');
            } catch (QueryException) {
                $this->assertSame([], $this->logger->records);
            }
        }

        // the class of the statements is back, whatever failed
        Manager::table('tags')->count();
        $this->assertNotInstanceOf(WatchedStatement::class, Manager::connection()->getPdo()->prepare('SELECT 1'));

        Manager::table('tags')->where('id', 1)->delete();
        $this->assertCount(1, $this->logger->records);
    }

    public function testAnotherStatementPreparedAfterAFailureIsLeftAlone(): void
    {
        $pdo = Manager::connection()->getPdo();
        $isLazy = 'pgsql' === Manager::connection()->getDriverName();

        try {
            Manager::connection()->update('UPDATE tags SET nope = 1 WHERE id = 1');
            $this->fail('The statement fails.');
        } catch (QueryException) {
            // MySQL and SQLite refuse it when it is prepared: the PDO still waits for it
        }

        $statement = $pdo->prepare('DELETE FROM tags WHERE id = 1');
        $this->assertSame($isLazy, !$statement instanceof WatchedStatement);
        $this->assertTrue($statement->execute());
        $this->assertSame([], $this->logger->records);

        try {
            Manager::connection()->update('UPDATE tags SET nope = 1 WHERE id = 1');
            $this->fail('The statement fails.');
        } catch (QueryException) {
            $this->provider->reset();
        }

        $this->assertNotInstanceOf(WatchedStatement::class, $pdo->prepare('DELETE FROM tags WHERE id = 1'));
    }

    public function testTheStatementClassOfTheApplicationIsPutBack(): void
    {
        $pdo = Manager::connection()->getPdo();
        $pdo->setAttribute(\PDO::ATTR_STATEMENT_CLASS, [ApplicationStatement::class, ['x']]);
        Manager::table('tags')->where('id', 1)->delete();

        $statement = $pdo->prepare('SELECT 1');
        $this->assertInstanceOf(ApplicationStatement::class, $statement);
        $this->assertSame('x', $statement->name);
        $this->assertCount(1, $this->logger->records);
    }

    public function testTheOptionOfAModelWinsOverTheOneOfTheProvider(): void
    {
        $this->provider->getConfiguration()->setEntities([
            Tag::class => ['direct_queries' => 'ignore'],
            Post::class => ['direct_queries' => null],
            TimestampedTag::class => [],
        ]);

        Tag::query()->where('id', 1)->delete();
        $this->assertSame([], $this->logger->records);

        Post::query()->where('id', 1)->update(['title' => 'x']);
        Manager::table('tags')->where('id', 2)->delete();
        $this->assertSame([Post::class, TimestampedTag::class], \array_map(static fn (array $record): mixed => $record[2]['entities'], $this->logger->records));
    }

    public function testOneModelIsWatched(): void
    {
        $dispatcher = new Dispatcher();
        Model::setEventDispatcher($dispatcher);
        Manager::connection()->setEventDispatcher($dispatcher);
        $provider = $this->createEloquentProvider(new Configuration([
            'entities' => [Tag::class => ['direct_queries' => 'warn'], Post::class => []],
        ]));
        $provider->setLogger($this->logger);

        Post::query()->where('id', 1)->update(['title' => 'x']);
        Tag::query()->where('id', 1)->delete();
        $this->assertCount(1, $this->logger->records);
        $this->assertSame(Tag::class, $this->logger->records[0][2]['entities']);
    }

    #[TestWith(['audited'])]
    #[TestWith([true])]
    public function testAnUnknownValueOfAModelIsRefused(mixed $value): void
    {
        $this->expectExceptionObject(new InvalidArgumentException('Model "'.Tag::class.'": "direct_queries" must be one of "ignore", "warn", "audit", or null.'));

        $this->createEloquentProvider(new Configuration(['entities' => [Tag::class => ['direct_queries' => $value]]]));
    }

    public function testNothingIsWatchedByDefault(): void
    {
        $this->assertSame('ignore', new Configuration([])->getDirectQueries());

        $dispatcher = new Dispatcher();
        Model::setEventDispatcher($dispatcher);
        $connection = $this->addConnection('ignored');
        $provider = $this->createEloquentProvider(new Configuration(['entities' => [Tag::class => []]]), $connection);
        $this->assertInstanceOf(EloquentProvider::class, $provider);

        $this->assertSame([], $this->callbacksOf($connection));
    }

    public function testTheConnectionsLaravelHasMadeAreWatched(): void
    {
        $connection = $this->addConnection('elsewhere');
        $dispatcher = new Dispatcher();
        Model::setEventDispatcher($dispatcher);
        Manager::connection()->setEventDispatcher($dispatcher);
        $this->createEloquentProvider(new Configuration(['direct_queries' => 'warn']));

        $this->assertCount(1, $this->callbacksOf($connection));
    }

    /**
     * @return array<mixed>
     */
    private function callbacksOf(Connection $connection): array
    {
        return new \ReflectionProperty(Connection::class, 'beforeExecutingCallbacks')->getValue($connection);
    }

    private function createAndInitEloquentProvider(): void
    {
        $this->logger = new MemoryLogger();
        $this->provider = $this->createEloquentProvider(new Configuration(['direct_queries' => 'warn']));
        $this->provider->setLogger($this->logger);
    }

    private function setupEntities(): void
    {
        for ($i = 1; $i <= 5; ++$i) {
            Manager::table('authors')->insert(['fullname' => "Author {$i}", 'email' => "a{$i}@example.com"]);
            Manager::table('tags')->insert(['title' => "Tag {$i}"]);
        }

        for ($i = 1; $i <= 4; ++$i) {
            Manager::table('posts')->insert(['title' => "Post {$i}", 'body' => 'x', 'author_id' => 1]);
        }

        foreach ([1, 3, 3] as $post) {
            Manager::table('comments')->insert(['body' => 'x', 'author' => 'y', 'post_id' => $post]);
        }

        $this->logger->records = [];
    }

    private function addConnection(string $name): Connection
    {
        $capsule = new \ReflectionProperty(Manager::class, 'instance')->getValue();
        $capsule->addConnection(['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''], $name);
        $connection = Manager::connection($name);
        $connection->setEventDispatcher(Model::getEventDispatcher());

        return $connection;
    }

    private static function invoke(Model $model, string $method, mixed ...$arguments): mixed
    {
        // protected on the model, called through its __call()
        return $model->{$method}(...$arguments);
    }

    private static function qualifier(): string
    {
        $url = (string) ($_ENV['DATABASE_URL'] ?? getenv('DATABASE_URL') ?: '');

        return match (true) {
            str_starts_with($url, 'mysql') => mb_ltrim((string) parse_url($url, PHP_URL_PATH), '/'),
            str_starts_with($url, 'pgsql') => 'public',
            default => 'main',
        };
    }
}
