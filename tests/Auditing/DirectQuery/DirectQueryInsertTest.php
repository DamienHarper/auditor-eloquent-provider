<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Eloquent\Tests\Auditing\DirectQuery;

use DH\Auditor\Event\LifecycleEvent;
use DH\Auditor\Model\Entry;
use DH\Auditor\Provider\Eloquent\Auditing\DirectQuery\ChangeRecorder;
use DH\Auditor\Provider\Eloquent\Auditing\DirectQuery\DirectQueryEvent;
use DH\Auditor\Provider\Eloquent\Auditing\DirectQuery\DirectQueryOutcome;
use DH\Auditor\Provider\Eloquent\Auditing\DirectQuery\UnauditableQueryException;
use DH\Auditor\Provider\Eloquent\Configuration;
use DH\Auditor\Provider\Eloquent\Persistence\Reader\Reader;
use DH\Auditor\Provider\Eloquent\Tests\Fixtures\DirectQuery\Label;
use DH\Auditor\Provider\Eloquent\Tests\Fixtures\MemoryLogger;
use DH\Auditor\Provider\Eloquent\Tests\Fixtures\Model\Comment;
use DH\Auditor\Provider\Eloquent\Tests\Fixtures\Model\Post;
use DH\Auditor\Provider\Eloquent\Tests\Fixtures\Model\Tag;
use DH\Auditor\Provider\Eloquent\Tests\Traits\Schema\BlogSchemaSetupTrait;
use Illuminate\Database\Capsule\Manager;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Events\StatementPrepared;
use Illuminate\Database\MySqlConnection;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/**
 * Direct INSERT statements with `direct_queries: 'audit'`: their entries, what the application gets from them, and those
 * that cannot be audited.
 *
 * @internal
 */
#[Small]
final class DirectQueryInsertTest extends TestCase
{
    use BlogSchemaSetupTrait;

    private MemoryLogger $logger;

    /** @var list<DirectQueryEvent> */
    private array $events = [];

    /**
     * @param \Closure(): mixed $change
     * @param list<string>      $titles titles of the tags inserted, whose keys follow those of the seed
     */
    #[DataProvider('provideTheRowsAreAuditedCases')]
    public function testTheRowsAreAudited(\Closure $change, array $titles, string $needs = ''): void
    {
        $this->skipUnless($needs);

        $change();

        $rows = Manager::table('tags')->where('id', '>', 2)->orderBy('id')->pluck('title', 'id')->all();
        $this->assertSame($titles, array_values($rows));
        $this->assertSame($rows, $this->titlesOf($this->entries(Tag::class)));
        $this->assertSame([], $this->logger->records);
        $this->assertCount(1, $this->events);
        $this->assertSame(DirectQueryOutcome::Audited, $this->events[0]->outcome);
        $this->assertSame(\count($titles), $this->events[0]->changes);
        $this->assertSame(0, Manager::connection()->transactionLevel());
    }

    /**
     * @return iterable<string, array{0: \Closure(): mixed, 1: list<string>, 2?: string}>
     */
    public static function provideTheRowsAreAuditedCases(): iterable
    {
        yield 'insert()' => [static fn () => Tag::query()->insert(['title' => 'x']), ['x']];

        yield 'several rows' => [static fn () => Manager::table('tags')->insert([['title' => 'x'], ['title' => 'y'], ['title' => 'z']]), ['x', 'y', 'z']];

        yield 'keys given' => [static fn () => Manager::table('tags')->insert([['title' => 'x', 'id' => 30], ['title' => 'y', 'id' => 20]]), ['y', 'x']];

        yield 'raw SQL with keys' => [static fn () => Manager::connection()->insert("/* c */ INSERT INTO tags (id, title) VALUES (30, ?), (31, '?') -- end", ['x']), ['x', '?']];

        yield 'named parameters' => [static fn () => Manager::connection()->insert('INSERT INTO tags (id, title) VALUES (:id, :title);', ['id' => 30, 'title' => 'x']), ['x']];

        yield 'raw SQL run by statement()' => [static fn () => Manager::connection()->statement("INSERT INTO tags (title) VALUES ('x')"), ['x']];

        yield 'keys generated on demand' => [static function (): void {
            // NULL is no key for PostgreSQL, 0 is one for SQLite and PostgreSQL
            Manager::connection()->insert(Manager::connection() instanceof MySqlConnection ? 'INSERT INTO tags (id, title) VALUES (?, ?), (?, ?), (NULL, ?), (DEFAULT, ?)' : 'INSERT INTO tags (title) VALUES (?), (?), (?), (?)', Manager::connection() instanceof MySqlConnection ? [0, 'a', null, 'b', 'c', 'd'] : ['a', 'b', 'c', 'd']);
        }, ['a', 'b', 'c', 'd']];

        yield 'insertGetId()' => [static fn () => Tag::query()->insertGetId(['title' => 'x']), ['x']];

        yield 'saveQuietly()' => [static fn () => new Tag()->forceFill(['title' => 'x'])->saveQuietly(), ['x']];

        yield 'insertOrIgnore()' => [static fn () => Tag::query()->insertOrIgnore(['title' => 'x']), ['x']];

        yield 'a row ignored' => [static fn () => Tag::query()->insertOrIgnore(['id' => 1, 'title' => 'x']), []];

        yield 'one row of two ignored' => [static fn () => Tag::query()->insertOrIgnore([['id' => 1, 'title' => 'x'], ['id' => 30, 'title' => 'y']]), ['y'], 'returning'];

        yield 'insertUsing()' => [static fn () => Tag::query()->insertUsing(['title'], Manager::table('tags')->select('title')->orderBy('id')), ['Tag 1', 'Tag 2'], 'select'];

        yield 'a value that must be a number' => [static fn () => Manager::connection()->insert('INSERT INTO tags (title) SELECT title FROM tags WHERE 5 > ? ORDER BY id LIMIT 1', [1]), ['Tag 1'], 'select'];

        yield 'a long statement' => [static fn () => Manager::connection()->insert("INSERT INTO tags (title) VALUES ('x'), ('y') /* ".str_repeat('-', 6_000).' */'), ['x', 'y']];

        yield 'insertUsing() without row' => [static fn () => Tag::query()->insertUsing(['title'], Manager::table('tags')->select('title')->where('id', 99)), [], 'select'];

        yield 'columns not named' => [static fn () => Manager::connection()->insert("INSERT INTO tags VALUES (30, 'x')"), ['x'], 'returning'];

        yield 'a key made by an expression' => [static fn () => Manager::connection()->insert("INSERT INTO tags (id, title) VALUES (15 + 15, 'x')"), ['x'], 'returning'];
    }

    public function testTheEntryTellsTheRowAsAModelWould(): void
    {
        Post::query()->insert(['title' => 'x', 'body' => 'y', 'author_id' => 1]);
        $post = new Post();
        $post->title = 'x';
        $post->body = 'y';
        $post->author_id = 1;
        $post->save();

        [$model, $direct] = $this->entries(Post::class);
        $this->assertTrue($direct->isDirect());
        $this->assertFalse($model->isDirect());
        $this->assertSame('insert', $direct->type);
        $this->assertSame($this->sorted($model->getDiffs()), $this->sorted($direct->getDiffs()));
        $this->assertSame('x', $direct->getDiffSource()['label'] ?? null);
    }

    public function testTheRootsOfTheRowsAreIndexed(): void
    {
        $this->useOptions(['entities' => [Comment::class => ['enabled' => true, 'roots' => ['post']]]]);
        $this->provider->getConfiguration()->getEntities();
        $this->setupAuditSchemas();

        Comment::query()->insert([['body' => 'x', 'author' => 'y', 'post_id' => 1], ['body' => 'x', 'author' => 'y', 'post_id' => null]]);

        $this->assertSame([1], Manager::table('audit_root')->pluck('root_id')->map(static fn (mixed $id): int => (int) $id)->all());
    }

    public function testTheRootsAndTheModelsAreThoseOfTheTimeOfTheStatement(): void
    {
        $created = [];
        $this->useOptions(['entity_label_resolver' => static function (Model $model) use (&$created): string {
            $created[] = $model->wasRecentlyCreated;

            return 'label';
        }, 'entities' => [Comment::class => ['enabled' => true, 'roots' => ['post.author']]]]);
        $this->provider->getConfiguration()->getEntities();
        $this->setupAuditSchemas();

        Manager::connection()->transaction(static function (): void {
            Comment::query()->insert(['body' => 'x', 'author' => 'y', 'post_id' => 1]);
            Manager::table('posts')->where('id', 1)->delete();
        });

        $this->assertSame(1, Manager::table('audit_root')->count(), 'Its post is gone at commit.');
        $this->assertContains(true, $created);
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testAKeyGivenByTheApplication(bool $isInTransaction): void
    {
        $this->useLabels();
        $insert = static function (): void {
            Label::query()->insert([['code' => 'b', 'title' => 'x'], ['code' => 'a', 'title' => 'y']]);
        };
        $isInTransaction ? Manager::connection()->transaction($insert) : $insert();

        $labels = [];
        foreach ($this->entries(Label::class) as $entry) {
            $labels[$entry->objectId] = $entry->getDiffs()['title']['new'];
        }

        ksort($labels);
        $this->assertSame(['a' => 'y', 'b' => 'x'], $labels);
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testTheApplicationGetsTheKeyOfItsRow(bool $isInTransaction): void
    {
        $connection = Manager::connection();
        if ('pgsql' === $connection->getDriverName()) {
            $this->markTestSkipped('PDO::lastInsertId() is the last value of a sequence on PostgreSQL.');
        }

        if ($isInTransaction) {
            $connection->beginTransaction();
        }

        // the audit entries have other identifiers
        $this->assertSame(3, Tag::query()->insertGetId(['title' => 'x']));
        $this->assertSame('3', $connection->getPdo()->lastInsertId());

        Tag::query()->insert([['title' => 'x'], ['title' => 'y']]);
        $this->assertSame('sqlite' === $connection->getDriverName() ? '5' : '4', $connection->getPdo()->lastInsertId());

        Tag::query()->insert(['id' => 40, 'title' => 'x']);
        $this->assertSame('40', $connection->getPdo()->lastInsertId());

        $connection->getPdo()->exec('DELETE FROM tags WHERE id = 40');
        Tag::query()->insert(['id' => 40, 'title' => 'x']);
        $this->assertSame('40', $connection->getPdo()->lastInsertId());

        if ($isInTransaction) {
            $connection->commit();
        }
        $this->assertSame([3 => 'x', 4 => 'x', 5 => 'y', 40 => 'x'], $this->titlesOf($this->entries(Tag::class)));
        $this->assertCount(5, $this->entries(Tag::class));
        $this->assertSame(4, Manager::table('tags')->where('id', '>', 2)->count());
    }

    public function testTheApplicationGetsNoKeyWhenNoneIsGenerated(): void
    {
        $this->skipUnless('mysql');
        $this->useLabels();

        Label::query()->insert(['code' => '12', 'title' => 'x']);

        $this->assertSame('0', Manager::connection()->getPdo()->lastInsertId());
        $this->assertSame(1, Label::query()->count());
        $this->assertCount(1, $this->entries(Label::class));
    }

    /**
     * The rows of a query of the application are still being read while the last insert id is given back.
     */
    public function testAnInsertWhileRowsAreRead(): void
    {
        $this->skipUnless('sqlite');

        $titles = [];
        foreach (Manager::connection()->cursor('SELECT title FROM tags WHERE id <= 2 ORDER BY id') as $tag) {
            $titles[] = $tag->title;
            $this->assertSame(2 + \count($titles), Tag::query()->insertGetId(['title' => 'x']));
        }

        $this->assertSame(['Tag 1', 'Tag 2'], $titles);
        $this->assertCount(2, $this->entries(Tag::class));
    }

    public function testTheApplicationGetsTheNumberOfRows(): void
    {
        $this->assertSame(2, Manager::connection()->affectingStatement("INSERT INTO tags (title) VALUES ('x'), ('y')"));
        $this->assertSame(1, Tag::query()->insertOrIgnore(['title' => 'x']));
        $this->assertSame(0, Tag::query()->insertOrIgnore(['id' => 1, 'title' => 'x']));
        $this->assertTrue(Manager::connection()->insert("INSERT INTO tags (title) VALUES ('x')"));
    }

    /**
     * @param array<mixed> $expected
     */
    #[DataProvider('provideTheApplicationGetsTheRowsOfItsReturningClauseCases')]
    public function testTheApplicationGetsTheRowsOfItsReturningClause(string $returning, int $fetchMode, array $expected, ?int $column = null): void
    {
        $this->skipUnless('returning');
        Manager::connection()->getEventDispatcher()->listen(StatementPrepared::class, static function (StatementPrepared $event) use ($fetchMode, $column): void {
            $event->statement->setFetchMode($fetchMode, ...null === $column ? [] : [$column]);
        });

        $rows = Manager::connection()->selectFromWriteConnection("INSERT INTO tags (title) VALUES ('x'), ('y') RETURNING ".$returning);

        // only the rows inserted are listened to: the reader sets its own mode
        Manager::connection()->getEventDispatcher()->forget(StatementPrepared::class);
        $this->assertSame($expected, \array_map(static fn (mixed $row): mixed => \is_object($row) ? ['object' => get_object_vars($row)] : $row, $rows));
        $this->assertSame([3 => 'x', 4 => 'y'], $this->titlesOf($this->entries(Tag::class)));
    }

    /**
     * @return iterable<string, array{0: string, 1: int, 2: array<mixed>, 3?: int}>
     */
    public static function provideTheApplicationGetsTheRowsOfItsReturningClauseCases(): iterable
    {
        yield 'a column' => ['id', \PDO::FETCH_OBJ, [['object' => ['id' => 3]], ['object' => ['id' => 4]]]];

        yield 'every column' => ['*', \PDO::FETCH_ASSOC, [['id' => 3, 'title' => 'x'], ['id' => 4, 'title' => 'y']]];

        yield 'every column and others' => ['* , upper(title) AS u, id', \PDO::FETCH_NUM, [[3, 'x', 'X', 3], [4, 'y', 'Y', 4]]];

        yield 'an alias' => ['title AS name, ID', \PDO::FETCH_BOTH, [['name' => 'x', 0 => 'x', self::isMySQL() ? 'ID' : 'id' => 3, 1 => 3], ['name' => 'y', 0 => 'y', self::isMySQL() ? 'ID' : 'id' => 4, 1 => 4]]];

        yield 'the same column twice' => ['title, id, title AS id', \PDO::FETCH_NUM, [['x', 3, 'x'], ['y', 4, 'y']]];

        yield 'constants' => ['true, title', \PDO::FETCH_COLUMN, ['x', 'y'], 1];

        yield 'an expression without alias' => ['id, upper(title)', \PDO::FETCH_NUM, [[3, 'X'], [4, 'Y']]];

        yield 'one column of each row' => ['id, title', \PDO::FETCH_COLUMN, ['x', 'y'], 1];

        yield 'pairs' => ['title, id', \PDO::FETCH_KEY_PAIR, ['x' => 3, 'y' => 4]];
    }

    public function testTheRowsAreReadOneByOne(): void
    {
        $this->skipUnless('returning');

        $rows = [];
        foreach (Manager::connection()->cursor("INSERT INTO tags (title) VALUES ('x'), ('y') RETURNING title", [], false) as $row) {
            $rows[] = $row->title;
        }

        $this->assertSame(['x', 'y'], $rows);
        $this->assertSame([['title' => 'x']], \array_map(get_object_vars(...), Manager::connection()->selectResultSets("INSERT INTO tags (title) VALUES ('x') RETURNING title", [], false)[0]));
        $this->assertSame([], Manager::connection()->selectFromWriteConnection('INSERT INTO tags (title) SELECT title FROM tags WHERE id = 99 RETURNING id'));
        $this->assertCount(3, $this->entries(Tag::class));
    }

    public function testAnotherFetchModeIsRefused(): void
    {
        $this->skipUnless('returning');
        Manager::connection()->getEventDispatcher()->listen(StatementPrepared::class, static function (StatementPrepared $event): void {
            $event->statement->setFetchMode(\PDO::FETCH_CLASS, \stdClass::class);
        });
        $this->expectException(QueryException::class);
        $this->expectExceptionMessage('cannot be fetched with mode');

        Manager::connection()->selectFromWriteConnection("INSERT INTO tags (title) VALUES ('x') RETURNING id");
    }

    /**
     * @param \Closure(): mixed $change
     */
    #[DataProvider('provideARefusalCases')]
    public function testARefusal(\Closure $change, string $reason, string $needs = ''): void
    {
        $this->skipUnless($needs);

        try {
            $change();
            $this->fail('The statement was not refused.');
        } catch (UnauditableQueryException $exception) {
            $this->assertStringContainsString($reason, $exception->reason);
        }

        $this->assertSame(2, Manager::table('tags')->where('title', 'like', 'Tag _')->count());
        $this->assertSame([], $this->events);

        $this->useOptions(['direct_queries_unsupported' => 'log']);
        $change();
        $this->assertCount(1, $this->logger->records);
        $this->assertSame('tags', $this->logger->records[0][2]['table']);
        $this->assertStringContainsString($reason, (string) $this->logger->records[0][2]['reason']);
        $this->assertSame(DirectQueryOutcome::NotAudited, $this->events[0]->outcome);
        $this->assertSame([], $this->entries(Tag::class));
    }

    /**
     * @return iterable<string, array{0: \Closure(): mixed, 1: string, 2?: string}>
     */
    public static function provideARefusalCases(): iterable
    {
        yield 'upsert()' => [static fn () => Tag::query()->upsert([['id' => 1, 'title' => 'x']], ['id'], ['title']), 'conflict'];

        yield 'REPLACE' => [static fn () => Manager::connection()->insert("REPLACE INTO tags (id, title) VALUES (1, 'x')"), 'REPLACE', 'mysql, sqlite'];

        yield 'OR FAIL' => [static fn () => Manager::connection()->insert("INSERT OR FAIL INTO tags (title) VALUES ('x')"), 'OR FAIL', 'sqlite'];

        yield 'MERGE' => [static fn () => Manager::connection()->statement("MERGE INTO tags USING (SELECT 1 AS id) AS s ON tags.id = s.id WHEN MATCHED THEN UPDATE SET title = 'x'"), 'MERGE', 'pgsql'];

        yield 'a star after another item' => [static fn () => Manager::connection()->selectFromWriteConnection("INSERT INTO tags (title) VALUES ('x') RETURNING id, *"), 'RETURNING', 'pgsql, sqlite'];

        yield 'INSERT IGNORE of several rows' => [static fn () => Tag::query()->insertOrIgnore([['title' => 'x'], ['title' => 'y']]), 'IGNORE', 'keys'];

        yield 'columns not named' => [static fn () => Manager::connection()->insert("INSERT INTO tags VALUES (30, 'x')"), 'name its columns', 'keys'];

        yield 'a key made by an expression' => [static fn () => Manager::connection()->insert("INSERT INTO tags (id, title) VALUES (15 + 15, 'x')"), 'sets the primary key', 'keys'];

        yield 'keys read by a SELECT' => [static fn () => Manager::table('tags')->insertUsing(['id', 'title'], Manager::table('tags')->selectRaw("id + 10, 'x'")->where('id', 1)), 'sets the primary key', 'keys'];
    }

    public function testAKeyThatIsNeitherGivenNorGenerated(): void
    {
        $this->skipUnless('keys');
        $this->useLabels();

        $this->expectException(UnauditableQueryException::class);
        $this->expectExceptionMessage('does not set the primary key');

        Label::query()->insert(['title' => 'x']);
    }

    public function testKeysGivenToSomeOfTheRows(): void
    {
        $this->skipUnless('keys');

        $this->expectException(QueryException::class);
        $this->expectExceptionMessage('it sets the key of some of its rows only');

        Tag::query()->insert([['id' => null, 'title' => 'x'], ['id' => 50, 'title' => 'y']]);
    }

    public function testAKeyOfZero(): void
    {
        $this->skipUnless('keys');
        Manager::connection()->statement("SET SESSION sql_mode = CONCAT(@@sql_mode, ',NO_AUTO_VALUE_ON_ZERO')");

        Tag::query()->insert(['id' => 0, 'title' => 'x']);

        $this->assertSame([0 => 'x'], $this->titlesOf($this->entries(Tag::class)));
    }

    /**
     * PDO::lastInsertId() of a statement run alone, and of the same one audited.
     */
    #[TestWith(["INSERT INTO tags VALUES (NULL, 'x'), (NULL, 'y')"])]
    #[TestWith(["INSERT INTO tags (title) VALUES ('x'), ('y')"])]
    #[TestWith(["INSERT INTO tags (id, title) VALUES (NULL, 'x'), (NULL, 'y')"])]
    #[TestWith(["INSERT INTO tags (id, title) VALUES (40, 'x'), (35, 'y')"])]
    #[TestWith(["INSERT INTO tags VALUES (40, 'x'), (41, 'y'), (42, 'z')"])]
    #[TestWith(["INSERT IGNORE INTO tags (id, title) VALUES (1, 'x')"])]
    #[TestWith(["INSERT INTO tags (id, title) SELECT 40, 'a' UNION ALL SELECT 41, 'b' UNION ALL SELECT 42, 'c' UNION ALL SELECT 43, 'd' UNION ALL SELECT 44, 'e'"])]
    public function testTheLastInsertIdIsTheOneOfTheStatement(string $sql): void
    {
        $this->skipUnless('mysql');
        $pdo = Manager::connection()->getPdo();
        $this->useOptions(['direct_queries_max_rows' => 2, 'direct_queries_unsupported' => 'log']);

        $pdo->exec('CREATE TEMPORARY TABLE reference LIKE tags');
        $pdo->exec("INSERT INTO reference (title) VALUES ('Tag 1'), ('Tag 2')");
        $pdo->exec(str_replace('tags', 'reference', $sql));
        $expected = $pdo->lastInsertId();

        Manager::connection()->insert($sql);

        $this->assertSame($expected, $pdo->lastInsertId());
    }

    public function testARowThatCannotBeReadByItsKey(): void
    {
        $this->skipUnless('keys');
        $this->useLabels();
        Manager::connection()->unprepared('CREATE TRIGGER labels_code BEFORE INSERT ON labels FOR EACH ROW SET NEW.code = UPPER(NEW.code), NEW.title = NEW.code');
        Manager::schema()->table('labels', static function (Blueprint $table): void {
            $table->string('code', 20)->collation('utf8mb4_bin')->change();
        });

        try {
            Label::query()->insert(['code' => 'a', 'title' => 'x']);
            $this->fail('The statement was not refused.');
        } catch (QueryException $exception) {
            $this->assertInstanceOf(UnauditableQueryException::class, $exception->getPrevious());
            $this->assertStringContainsString('only 0 of the 1 rows', $exception->getMessage());
        }

        $this->assertSame(0, Manager::table('labels')->count());
    }

    /**
     * With this mode, the keys of an INSERT … SELECT may be mixed with those of another one.
     */
    public function testAnInsertOfASelectWithInterleavedKeys(): void
    {
        $this->skipUnless('keys');
        if (2 !== $this->lockMode()) {
            $this->markTestSkipped('For innodb_autoinc_lock_mode = 2 only.');
        }

        $insert = static fn () => Tag::query()->insertUsing(['title'], Manager::table('tags')->select('title'));

        try {
            $insert();
            $this->fail('The statement was not refused.');
        } catch (QueryException $exception) {
            $this->assertInstanceOf(UnauditableQueryException::class, $exception->getPrevious());
            $this->assertStringContainsString('innodb_autoinc_lock_mode', $exception->getMessage());
        }

        $this->assertSame(2, Manager::table('tags')->count());

        $this->useOptions(['direct_queries_unsupported' => 'log']);
        $insert();
        $this->assertSame(4, Manager::table('tags')->count());
        $this->assertCount(1, $this->logger->records);
    }

    /**
     * The keys of a statement are then spaced out (several servers accepting writes).
     */
    public function testTheStepOfTheGeneratedKeys(): void
    {
        $this->skipUnless('mysql');
        Manager::connection()->statement('SET SESSION auto_increment_increment = 7');

        Tag::query()->insert([['title' => 'x'], ['title' => 'y'], ['title' => 'z']]);

        $this->assertSame(['x', 'y', 'z'], array_values($this->titlesOf($this->entries(Tag::class))));
        $this->assertSame(Manager::table('tags')->where('id', '>', 2)->pluck('title', 'id')->all(), $this->titlesOf($this->entries(Tag::class)));
    }

    public function testTooManyRowsAreRefusedBeforeTheyAreInserted(): void
    {
        $this->useOptions(['direct_queries_max_rows' => 2]);
        Tag::query()->insert([['title' => 'x'], ['title' => 'y']]);
        $this->assertCount(2, $this->entries(Tag::class));

        $this->expectException(UnauditableQueryException::class);
        $this->expectExceptionMessage('it inserts more than 2 rows ("direct_queries_max_rows" option)');

        Tag::query()->insert([['title' => 'x'], ['title' => 'y'], ['title' => 'z']]);
    }

    public function testTooManyRowsOfASelectAreRolledBack(): void
    {
        $this->skipUnless('select');
        $this->useOptions(['direct_queries_max_rows' => 1]);
        $insert = static fn () => Tag::query()->insertUsing(['title'], Manager::table('tags')->select('title')->where('id', '<=', 2));

        try {
            $insert();
            $this->fail('The statement was not refused.');
        } catch (QueryException $exception) {
            $this->assertStringContainsString('it inserted more than 1 rows', $exception->getMessage());
        }

        $this->assertSame(2, Manager::table('tags')->count());

        // the transaction of the application cannot be committed
        try {
            Manager::connection()->transaction(static function () use ($insert): void {
                try {
                    $insert();
                } catch (QueryException) {
                }
            });
            $this->fail('The transaction was committed.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('The transaction cannot be committed', $exception->getMessage());
        }

        $this->assertSame(2, Manager::table('tags')->count());

        $this->useOptions(['direct_queries_max_rows' => 1, 'direct_queries_unsupported' => 'log']);
        $this->assertSame(2, $insert());
        $this->assertSame(4, Manager::table('tags')->count());
        $this->assertSame(2, $this->logger->records[0][2]['rows']);
        $this->assertSame([], $this->entries(Tag::class));
    }

    public function testTheRowsAreRolledBackWhenTheirEntriesCannotBeWritten(): void
    {
        $this->provider->getAuditor()->getEventDispatcher()->addListener(LifecycleEvent::class, static function (): never {
            throw new \RuntimeException('no');
        });

        try {
            Tag::query()->insert(['title' => 'x']);
            $this->fail('The failure was not reported.');
        } catch (\Throwable $throwable) {
            $this->assertStringContainsString('no', $throwable->getMessage());
        }

        $this->assertSame(2, Manager::table('tags')->count());
        $this->assertSame(0, Manager::connection()->transactionLevel());
    }

    public function testAnInsertThatFails(): void
    {
        try {
            Tag::query()->insert(['id' => 1, 'title' => 'x']);
            $this->fail('The failure was not reported.');
        } catch (QueryException $exception) {
            $this->assertStringStartsWith('23', (string) $exception->getCode());
            $this->assertStringNotContainsString('dh_auditor', $exception->getSql());
        }

        $this->assertSame([], $this->events);
        $this->assertSame([], $this->entries(Tag::class));
    }

    #[TestWith(['sqlite', '3.34.1', false])]
    #[TestWith(['sqlite', '3.35.0', true])]
    #[TestWith(['mysql', '8.4.3', false])]
    #[TestWith(['mysql', '10.4.34-MariaDB', false])]
    #[TestWith(['mysql', '5.5.5-10.5.0-MariaDB-log', true])]
    #[TestWith(['mariadb', '11.8.2-MariaDB', true])]
    #[TestWith(['pgsql', '9.6', true])]
    public function testTheDatabasesThatReturnTheRowsOfAnInsert(string $driver, string $version, bool $expected): void
    {
        $pdo = new class($version) extends \PDO {
            public function __construct(private readonly string $version)
            {
                parent::__construct('sqlite::memory:');
            }

            public function getAttribute(int $attribute): mixed
            {
                return \PDO::ATTR_SERVER_VERSION === $attribute ? $this->version : parent::getAttribute($attribute);
            }
        };

        $this->assertSame($expected, ChangeRecorder::hasInsertReturning(new Connection($pdo, '', '', ['driver' => $driver])));
    }

    private function lockMode(): int
    {
        return (int) Manager::connection()->scalar('SELECT @@innodb_autoinc_lock_mode');
    }

    /**
     * @param string $needs drivers, or "returning" (INSERT … RETURNING), "keys" (rows read by their keys), "select"
     *                      (INSERT … SELECT can be audited)
     */
    private function skipUnless(string $needs): void
    {
        $connection = Manager::connection();
        $isMet = match ($needs) {
            '' => true,
            'returning' => ChangeRecorder::hasInsertReturning($connection),
            'keys' => !ChangeRecorder::hasInsertReturning($connection),
            'select' => ChangeRecorder::hasInsertReturning($connection) || 2 !== $this->lockMode(),
            default => str_contains($needs, $connection->getDriverName()),
        };

        if (!$isMet) {
            $this->markTestSkipped(\sprintf('For %s only.', $needs));
        }
    }

    private static function isMySQL(): bool
    {
        return str_starts_with((string) ($_ENV['DATABASE_URL'] ?? getenv('DATABASE_URL') ?: ''), 'mysql');
    }

    private function useLabels(): void
    {
        Manager::schema()->create('labels', static function (Blueprint $table): void {
            $table->string('code', 20)->primary();
            $table->string('title', 255);
        });
        $this->provider->getConfiguration()->setEntities([Label::class => ['enabled' => true]]);
        $this->setupAuditSchemas();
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

    /**
     * @param list<Entry> $entries
     *
     * @return array<int, string> new titles, by key of the object
     */
    private function titlesOf(array $entries): array
    {
        $titles = [];
        foreach ($entries as $entry) {
            $this->assertSame('insert', $entry->type);
            $this->assertTrue($entry->isDirect());
            $this->assertSame(['title'], array_keys($entry->getDiffs()));
            $this->assertNull($entry->getDiffs()['title']['old']);
            $titles[(int) $entry->objectId] = $entry->getDiffs()['title']['new'];
        }

        ksort($titles);

        return $titles;
    }

    private function sorted(array $values): array
    {
        ksort($values);
        foreach ($values as &$value) {
            ksort($value);
        }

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
        $pdo = Manager::connection()->getPdo();
        $pdo->exec("INSERT INTO tags (title) VALUES ('Tag 1'), ('Tag 2')");
        $pdo->exec("INSERT INTO authors (fullname, email) VALUES ('Author', 'a@example.com')");
        $pdo->exec("INSERT INTO posts (title, body, author_id) VALUES ('Post', 'x', 1)");
    }
}
