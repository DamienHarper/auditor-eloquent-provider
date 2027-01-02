<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Eloquent\Tests\Persistence\Reader;

use DH\Auditor\Blame\BlameContext;
use DH\Auditor\Exception\AccessDeniedException;
use DH\Auditor\Exception\InvalidArgumentException;
use DH\Auditor\History\BlameOrigin;
use DH\Auditor\History\HistoryGrouper;
use DH\Auditor\Model\Entry;
use DH\Auditor\Provider\Eloquent\Configuration;
use DH\Auditor\Provider\Eloquent\Persistence\Reader\Filter\RootFilter;
use DH\Auditor\Provider\Eloquent\Persistence\Reader\Filter\SimpleFilter;
use DH\Auditor\Provider\Eloquent\Persistence\Reader\Query;
use DH\Auditor\Provider\Eloquent\Persistence\Reader\Reader;
use DH\Auditor\Provider\Eloquent\Persistence\Reader\RootQuery;
use DH\Auditor\Provider\Eloquent\Tests\Fixtures\Model\Author;
use DH\Auditor\Provider\Eloquent\Tests\Fixtures\Model\Comment;
use DH\Auditor\Provider\Eloquent\Tests\Fixtures\Model\Post;
use DH\Auditor\Provider\Eloquent\Tests\Fixtures\Model\Tag;
use DH\Auditor\Provider\Eloquent\Tests\Traits\Schema\BlogSchemaSetupTrait;
use DH\Auditor\Reader\EntryCriteria;
use Illuminate\Database\Capsule\Manager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;

/**
 * The history of an audit root (Reader::createRootQuery(), RootQuery, RootPage).
 *
 * @internal
 */
#[Small]
final class RootQueryTest extends TestCase
{
    use BlogSchemaSetupTrait;

    private int $batchSize = 0;

    private Author $alice;

    private Author $bob;

    private Post $post;

    private Comment $first;

    private Comment $second;

    public function testHistoryOfARoot(): void
    {
        $query = $this->reader()->createRootQuery(Author::class, $this->alice->id);
        $entries = iterator_to_array($query->iterate(), false);

        $this->assertSame([
            'Author#1 update -',
            'Post#1 update author',         // moved to Bob: indexed under its old author too
            'Comment#1 update post.author',
            'Post#1 update author',
            'Post#1 insert author',
            'Comment#2 insert post.author',
            'Comment#1 insert post.author',
            'Author#1 insert -',
        ], \array_map($this->describe(...), $entries), 'The edit of the second comment, made after the move, is not in the history of Alice.');
        $this->assertSame(8, $query->count());
        $this->assertSame(Author::class, $query->getRootClass());
        $this->assertSame((string) $this->alice->id, $query->getRootId());
        $this->assertCount(5, array_unique(\array_map(static fn (Entry $entry): ?string => $entry->transactionId, $entries)));
    }

    public function testHistoryOfTheNewRoot(): void
    {
        $entries = iterator_to_array($this->reader()->createRootQuery(Author::class, $this->bob->id, ['self' => false])->iterate(), false);

        $this->assertSame(['Comment#2 update post.author', 'Post#1 update author'], \array_map($this->describe(...), $entries));
    }

    public function testPathsAndIncludeOptions(): void
    {
        $reader = $this->reader();

        $comments = iterator_to_array($reader->createRootQuery(Author::class, $this->alice->id, ['paths' => ['post.author']])->iterate(), false);
        $this->assertSame(['Comment#1 update post.author', 'Comment#2 insert post.author', 'Comment#1 insert post.author'], \array_map($this->describe(...), $comments), 'Filtering on paths leaves the root itself out.');

        $posts = iterator_to_array($reader->createRootQuery(Author::class, $this->alice->id, ['include' => [Post::class], 'self' => false])->iterate(), false);
        $this->assertCount(3, $posts);
        $this->assertSame([Post::class], array_values(array_unique(\array_map(static fn (Entry $entry): ?string => $entry->entity, $posts))));

        $self = iterator_to_array($reader->createRootQuery(Author::class, $this->alice->id, ['include' => [Author::class]])->iterate(), false);
        $this->assertSame(['Author#1 update -', 'Author#1 insert -'], \array_map($this->describe(...), $self));
    }

    public function testFiltersApplyToEveryTable(): void
    {
        $reader = $this->reader();
        $id = $this->alice->id;

        $this->assertSame(4, $reader->createRootQuery(Author::class, $id, ['type' => 'insert'])->count());
        $this->assertSame(8, $reader->createRootQuery(Author::class, $id, ['blame_origin' => BlameOrigin::Http])->count());
        $this->assertSame(0, $reader->createRootQuery(Author::class, $id, ['blame_origin' => ['console', 'messenger']])->count());
        $this->assertSame(2, $reader->createRootQuery(Author::class, $id, ['changed_field' => 'title'])->count());
        $this->assertSame(0, $reader->createRootQuery(Author::class, $id, ['blame_id' => 'nobody'])->count());
        $this->assertSame(3, $reader->createRootQuery(Author::class, $id)->addFilter(new SimpleFilter(Query::TYPE, 'insert'))->addFilter(new SimpleFilter(Query::OBJECT_ID, '1'))->count(), 'Filters added to the history apply to every table.');
    }

    public function testPagesKeepTransactionsWhole(): void
    {
        $query = $this->reader()->createRootQuery(Author::class, $this->alice->id);
        $all = \array_map($this->describe(...), iterator_to_array($query->iterate(), false));

        $page = $query->fetch(5);
        $this->assertSame(['Author#1 update -', 'Post#1 update author', 'Comment#1 update post.author', 'Post#1 update author', 'Post#1 insert author', 'Comment#2 insert post.author', 'Comment#1 insert post.author', 'Author#1 insert -'], \array_map($this->describe(...), $page->entries), 'The page is extended to the end of the transaction of its last entry.');
        $this->assertFalse($page->hasMore);
        $this->assertCount(5, $page->group());

        $exact = $query->fetch(5, groupKey: false);
        $this->assertCount(5, $exact->entries);
        $this->assertTrue($exact->hasMore);

        $byObject = $query->fetch(6, groupKey: static fn (Entry $entry): string => (string) $entry->entity);
        $this->assertCount(7, $byObject->entries, 'A key callable keeps its own groups whole.');

        // reading page after page gives the whole history, once
        foreach ([1, 2, 5, 100] as $limit) {
            foreach ([null, false, new HistoryGrouper()] as $groupKey) {
                $read = [];
                $after = null;
                do {
                    $page = $query->fetch($limit, $after, groupKey: $groupKey);
                    array_push($read, ...\array_map($this->describe(...), $page->entries));
                    $after = $page->lastCursor;
                } while ($page->hasMore);

                $this->assertSame($all, $read, \sprintf('Pages of %d entries.', $limit));
            }
        }
    }

    public function testPagesOfTransactions(): void
    {
        $query = $this->reader()->createRootQuery(Author::class, $this->alice->id);
        $all = \array_map($this->describe(...), iterator_to_array($query->iterate(), false));
        $transactions = \count(new HistoryGrouper()->group(iterator_to_array($query->iterate(), false)));

        $page = $query->fetchTransactions(4);
        $this->assertSame(['Author#1 update -', 'Post#1 update author', 'Comment#1 update post.author', 'Post#1 update author'], \array_map($this->describe(...), $page->entries));
        $this->assertCount(4, $page->group());
        $this->assertTrue($page->hasMore);
        $this->assertSame(5, $transactions);
        $this->assertSame($transactions, $query->countTransactions());
        $this->assertGreaterThan($transactions, $query->count());

        // every page but the last holds the given number of transactions, and the pages give the whole history, once
        foreach ([1, 2, 3, 100] as $limit) {
            $read = [];
            $after = null;
            do {
                $page = $query->fetchTransactions($limit, $after);
                if ($page->hasMore) {
                    $this->assertCount($limit, $page->group(), \sprintf('Pages of %d transactions.', $limit));
                }

                array_push($read, ...\array_map($this->describe(...), $page->entries));
                $after = $page->lastCursor;
            } while ($page->hasMore);

            $this->assertSame($all, $read, \sprintf('Pages of %d transactions.', $limit));
        }

        $this->expectException(InvalidArgumentException::class);
        $query->fetchTransactions(0);
    }

    public function testNewerEntriesSinceACursor(): void
    {
        $query = $this->reader()->createRootQuery(Author::class, $this->alice->id);
        $cursors = array_keys(iterator_to_array($query->iterate()));

        // since the 3rd entry (the edit of the first comment)
        $newer = $query->fetch(50, since: $cursors[2]);
        $this->assertSame(['Author#1 update -', 'Post#1 update author'], \array_map($this->describe(...), $newer->entries));
        $this->assertFalse($newer->hasMore);
        $this->assertSame($cursors[0], $newer->firstCursor);
        $this->assertSame($cursors[1], $newer->lastCursor);

        // inside a transaction: the entries of the same transaction after the cursor
        $this->assertSame(['Author#1 update -', 'Post#1 update author', 'Comment#1 update post.author', 'Post#1 update author', 'Post#1 insert author', 'Comment#2 insert post.author'], \array_map($this->describe(...), $query->fetch(50, since: $cursors[6])->entries));

        $this->assertTrue($query->fetch(50, since: $cursors[0])->isEmpty());
        $this->assertSame(['Comment#1 insert post.author', 'Author#1 insert -'], \array_map($this->describe(...), iterator_to_array($query->iterate($cursors[5]), false)), 'Entries after a cursor in the middle of a transaction.');
        $this->assertSame(['Comment#2 insert post.author'], \array_map($this->describe(...), iterator_to_array($query->iterate($cursors[4], $cursors[6]), false)), 'Between two cursors.');
    }

    public function testInvalidCursor(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->reader()->createRootQuery(Author::class, $this->alice->id)->fetch(10, 'not-a-cursor');
    }

    /**
     * A cursor edited by hand keeps its shape but not a date the database can compare (PostgreSQL rejects it).
     */
    #[DataProvider('provideForgedCursorCases')]
    public function testForgedCursor(string $cursor): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid history cursor');

        $this->reader()->createRootQuery(Author::class, $this->alice->id)->fetch(10, $cursor);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideForgedCursorCases(): iterable
    {
        foreach ([
            'not a date' => ['x', '', Author::class, 1],
            'no time' => ['2026-11-20', '', Author::class, 1],
            'no such month' => ['2026-13-01 10:00:00', '', Author::class, 1],
            'no such day' => ['2026-02-30 10:00:00', '', Author::class, 1],
            'too precise' => ['2026-11-20 10:00:00.1234567', '', Author::class, 1],
            'SQL' => ["2026-11-20 10:00:00' OR 1=1 --", '', Author::class, 1],
            'trailing line break' => ["2026-11-20 10:00:00\n", '', Author::class, 1],
            'three parts' => ['2026-11-20 10:00:00', '', Author::class],
            'five parts' => ['2026-11-20 10:00:00', '', Author::class, 1, 2],
            'id as a string' => ['2026-11-20 10:00:00', '', Author::class, '1'],
            'transaction as a number' => ['2026-11-20 10:00:00', 1, Author::class, 1],
            'entity as a number' => ['2026-11-20 10:00:00', '', 1, 1],
            'date as a number' => [20_261_120, '', Author::class, 1],
        ] as $name => $position) {
            yield $name => [mb_rtrim(strtr(base64_encode(json_encode($position, JSON_THROW_ON_ERROR)), '+/', '-_'), '=')];
        }

        yield 'not JSON' => [mb_rtrim(strtr(base64_encode('{'), '+/', '-_'), '=')];

        yield 'nested too deep' => [mb_rtrim(strtr(base64_encode(json_encode([['2026-11-20 10:00:00'], '', Author::class, 1], JSON_THROW_ON_ERROR)), '+/', '-_'), '=')];
    }

    public function testCursorsOfTheReaderAreValid(): void
    {
        $query = $this->reader()->createRootQuery(Author::class, $this->alice->id);
        $first = $query->fetch(1);
        $this->assertIsString($first->lastCursor);

        $this->assertFalse($query->fetch(50, $first->lastCursor)->isEmpty(), 'A cursor read from the database is accepted.');
    }

    public function testIsCursor(): void
    {
        $page = $this->reader()->createRootQuery(Author::class, $this->alice->id)->fetch(1);
        $this->assertIsString($page->firstCursor);

        $this->assertTrue(RootQuery::isCursor($page->firstCursor));
        $this->assertFalse(RootQuery::isCursor(''));
        $this->assertFalse(RootQuery::isCursor('not-a-cursor'));
        $this->assertFalse(RootQuery::isCursor(mb_rtrim(strtr(base64_encode(json_encode(['x', '', Author::class, 1], JSON_THROW_ON_ERROR)), '+/', '-_'), '=')));
        $this->assertTrue(RootQuery::isCursor(mb_rtrim(strtr(base64_encode(json_encode(['2026-11-20 10:00:00.5', '', Author::class, 1], JSON_THROW_ON_ERROR)), '+/', '-_'), '=')));
    }

    public function testFindReadsTheHistoryOfARoot(): void
    {
        $reader = $this->reader();
        $id = (string) $this->alice->id;
        $all = \array_map($this->describe(...), iterator_to_array($reader->createRootQuery(Author::class, $id)->iterate(), false));

        $read = [];
        $after = null;
        do {
            $page = $reader->find(new EntryCriteria(rootClass: Author::class, rootId: $id), 2, $after);
            array_push($read, ...\array_map($this->describe(...), $page->entries));
            $after = $page->nextCursor;
        } while ($page->hasMore());

        $this->assertSame($all, $read);

        $comments = $reader->find(new EntryCriteria(rootClass: Author::class, rootId: $id, rootPaths: ['post.author'], types: ['insert']), 100);
        $this->assertSame(['Comment#2 insert post.author', 'Comment#1 insert post.author'], \array_map($this->describe(...), $comments->entries));

        $posts = $reader->find(new EntryCriteria(entities: [Post::class], rootClass: Author::class, rootId: $id), 100);
        $this->assertSame([Post::class], array_values(array_unique(\array_map(static fn (Entry $entry): ?string => $entry->entity, $posts->entries))), 'The entities narrow the models read, the root included.');
    }

    public function testFindChecksTheRolesOfTheModelsOfARootHistory(): void
    {
        $reader = $this->reader();
        $id = (string) $this->alice->id;
        $this->provider->getAuditor()->getConfiguration()->setRoleChecker(static fn (string $entity): bool => Comment::class !== $entity);

        $entities = \array_map(static fn (Entry $entry): ?string => $entry->entity, $reader->find(new EntryCriteria(rootClass: Author::class, rootId: $id), 100)->entries);
        $this->assertContains(Post::class, $entities);
        $this->assertNotContains(Comment::class, $entities, 'The models the user cannot read are skipped.');

        $this->expectException(AccessDeniedException::class);
        $reader->find(new EntryCriteria(entities: [Comment::class], rootClass: Author::class, rootId: $id));
    }

    public function testOnlyTheRolesOfTheRootAreChecked(): void
    {
        $this->provider->getAuditor()->getConfiguration()->setRoleChecker(static fn (string $entity): bool => Author::class === $entity);

        $this->assertSame(8, $this->reader()->createRootQuery(Author::class, $this->alice->id)->count());

        $this->expectException(AccessDeniedException::class);
        $this->reader()->createRootQuery(Post::class, $this->post->id);
    }

    public function testBatchedRootsAreIndexed(): void
    {
        $this->tearDown();
        $this->batchSize = 3;
        $this->setUp();

        $this->assertSame(8, $this->reader()->createRootQuery(Author::class, $this->alice->id)->count());
        $this->assertSame(2, $this->reader()->createRootQuery(Author::class, $this->bob->id, ['self' => false])->count());
    }

    public function testReadScopeAppliesToEveryQuery(): void
    {
        $this->configuration()->setReadScope(static function (Query $query, string $entity): void {
            $query->addFilter(new SimpleFilter(Query::TYPE, 'insert'));
        });

        $history = $this->reader()->createRootQuery(Author::class, $this->alice->id);
        $this->assertSame(4, $history->count());
        $this->assertCount(4, iterator_to_array($history->iterate(), false));
        $this->assertSame(['insert'], array_values(array_unique(\array_map(static fn (Entry $entry): string => $entry->type, $history->fetch(100, groupKey: false)->entries))));
    }

    public function testAReadScopeWithItsOwnRootFilter(): void
    {
        $post = $this->post->id;
        // a scope made of a root filter: only the entries of the history of the post
        $this->configuration()->setReadScope(static function (Query $query) use ($post): void {
            $query->addFilter(new RootFilter(Post::class, $post));
        });

        $entries = iterator_to_array($this->reader()->createRootQuery(Author::class, $this->alice->id)->iterate(), false);

        $this->assertNotEmpty($entries);
        $this->assertSame([Comment::class], array_values(array_unique(\array_map(static fn (Entry $entry): string => (string) $entry->entity, $entries))), 'Only the comments are in both histories.');
        $this->assertSame(['post.author'], array_values(array_unique(\array_map(static fn (Entry $entry): ?string => $entry->rootPath, $entries))), 'The path is the one of the history, not of the scope.');
    }

    public function testSeveralChangesInOneTransaction(): void
    {
        $reader = $this->reader();
        $alice = $reader->createRootQuery(Author::class, $this->alice->id, ['self' => false])->count();
        $bob = $reader->createRootQuery(Author::class, $this->bob->id, ['self' => false])->count();

        Manager::connection()->transaction(function (): void {
            $this->first->update(['body' => 'Edited under Bob']);
            $this->post->update(['author_id' => $this->alice->id]);
        });

        $this->assertSame($bob + 2, $reader->createRootQuery(Author::class, $this->bob->id, ['self' => false])->count(), 'The comment edit and the move are in the history of Bob.');
        $this->assertSame($alice + 1, $reader->createRootQuery(Author::class, $this->alice->id, ['self' => false])->count(), 'The move is in the history of Alice.');
    }

    public function testBlameOrigins(): void
    {
        $stack = $this->provider->getAuditor()->getConfiguration()->getBlameContextStack();
        $stack->run(new BlameContext('console', 'app:rename'), fn (): bool => $this->alice->update(['fullname' => 'Alice (console)']));
        $stack->run(new BlameContext('messenger', 'App\Message\Rename'), fn (): bool => $this->alice->update(['fullname' => 'Alice (messenger)']));
        $this->provider->getAuditor()->getConfiguration()->setSecurityProvider(static fn (): array => [null, null]);
        $this->alice->update(['fullname' => 'Alice (system)']);
        foreach ([new BlameContext('console', 'audit:revert'), new BlameContext('messenger', 'App\Message\Revert'), BlameContext::agent('support', 'undo'), null] as $index => $within) {
            // a revert has the origin of the context it ran in
            $stack->run(BlameContext::revert(['T1'], $within), fn (): bool => $this->alice->update(['fullname' => 'Alice (revert '.$index.')']));
        }

        $stack->run(new BlameContext('import', data: ['origin' => 'console']), fn (): bool => $this->alice->update(['fullname' => 'Alice (import)']));

        $reader = $this->reader();
        foreach ([[BlameOrigin::Console, 2], [BlameOrigin::Messenger, 2], [BlameOrigin::Agent, 1], [BlameOrigin::System, 3]] as [$origin, $count]) {
            $this->assertSame($count, $reader->createRootQuery(Author::class, $this->alice->id, ['blame_origin' => $origin])->count(), $origin->value);
        }

        $this->assertSame(8, $reader->createRootQuery(Author::class, $this->alice->id, ['blame_origin' => BlameOrigin::Http])->count());
    }

    public function testThePageSizeIsPositive(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->reader()->createRootQuery(Author::class, $this->alice->id)->fetch(0);
    }

    public function testUnknownPath(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Unknown root paths in "paths": unknown.');

        $this->reader()->createRootQuery(Author::class, $this->alice->id, ['paths' => ['unknown']]);
    }

    public function testThePathsOfARootResolverAreNotChecked(): void
    {
        $this->configuration()->setRootResolver(static fn (): array => []);

        $this->assertSame(0, $this->reader()->createRootQuery(Author::class, $this->alice->id, ['paths' => ['anything']])->count());
    }

    public function testUnknownModelInInclude(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Unknown audited models in "include": stdClass.');

        $this->reader()->createRootQuery(Author::class, $this->alice->id, ['include' => [\stdClass::class]]);
    }

    public function testTheRootIsAModel(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('"stdClass" is not an Eloquent model.');

        $this->reader()->createRootQuery(\stdClass::class, 1);
    }

    private function configureEntities(): void
    {
        $this->provider->getConfiguration()->setEntities([
            Author::class => ['enabled' => true],
            Post::class => ['enabled' => true, 'roots' => ['author']],
            Comment::class => ['enabled' => true, 'roots' => ['post', 'post.author']],
            Tag::class => ['enabled' => true],
        ]);
    }

    private function createAndInitEloquentProvider(): void
    {
        $this->provider = $this->createEloquentProvider(new Configuration(['batch_size' => $this->batchSize]));
    }

    private function setupEntities(): void
    {
        $connection = Manager::connection();

        // T1: Alice writes a post, commented twice
        $connection->transaction(function (): void {
            $this->alice = Author::create(['fullname' => 'Alice', 'email' => 'alice@example.com']);
            $this->bob = Author::create(['fullname' => 'Bob', 'email' => 'bob@example.com']);
            $this->post = Post::create(['title' => 'Hello', 'body' => 'Body', 'created_at' => '2026-01-01 00:00:00', 'author_id' => $this->alice->id]);
            $this->first = Comment::create(['body' => 'First', 'author' => 'Carol', 'created_at' => '2026-01-01 00:00:00', 'post_id' => $this->post->id]);
            $this->second = Comment::create(['body' => 'Second', 'author' => 'Dave', 'created_at' => '2026-01-01 00:00:00', 'post_id' => $this->post->id]);
        });

        // T2: the post is renamed
        $this->post->update(['title' => 'Hello world']);

        // T3: a comment is edited
        $this->first->update(['body' => 'First!']);

        // T4: the post moves to Bob
        $this->post->update(['author_id' => $this->bob->id]);

        // T5: Alice is renamed, the second comment is edited (now under Bob)
        $connection->transaction(function (): void {
            $this->alice->update(['fullname' => 'Alice Martin']);
            $this->second->update(['body' => 'Second!']);
        });
    }

    private function reader(): Reader
    {
        return new Reader($this->provider);
    }

    private function configuration(): Configuration
    {
        $configuration = $this->provider->getConfiguration();
        $this->assertInstanceOf(Configuration::class, $configuration);

        return $configuration;
    }

    private function describe(Entry $entry): string
    {
        $class = (string) $entry->entity;

        return \sprintf('%s#%s %s %s', mb_substr($class, (int) mb_strrpos($class, '\\') + 1), $entry->objectId, $entry->type, $entry->rootPath ?? '-');
    }
}
