<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Eloquent\Tests\Auditing\Root;

use DH\Auditor\Event\LifecycleEvent;
use DH\Auditor\Exception\AccessDeniedException;
use DH\Auditor\Exception\InvalidArgumentException;
use DH\Auditor\Model\Entry;
use DH\Auditor\Model\TransactionType;
use DH\Auditor\Provider\Eloquent\Configuration;
use DH\Auditor\Provider\Eloquent\Persistence\Reader\Filter\RootFilter;
use DH\Auditor\Provider\Eloquent\Persistence\Reader\Query;
use DH\Auditor\Provider\Eloquent\Persistence\Reader\Reader;
use DH\Auditor\Provider\Eloquent\Tests\Fixtures\Model\Author;
use DH\Auditor\Provider\Eloquent\Tests\Fixtures\Model\Comment;
use DH\Auditor\Provider\Eloquent\Tests\Fixtures\Model\Post;
use DH\Auditor\Provider\Eloquent\Tests\Fixtures\Model\Tag;
use DH\Auditor\Provider\Eloquent\Tests\Traits\Schema\BlogSchemaSetupTrait;
use DH\Auditor\Reader\EntryCriteria;
use Illuminate\Database\Capsule\Manager;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[Small]
final class RootIndexTest extends TestCase
{
    use BlogSchemaSetupTrait {
        tearDown as private dropTables;
    }

    protected function tearDown(): void
    {
        Model::preventLazyLoading(false);

        $this->dropTables();
    }

    public function testRootIndexTableIsCreated(): void
    {
        $this->assertTrue(Manager::schema()->hasTable('audit_root'));
    }

    public function testHistoryOfARootHoldsItsOwnEntriesAndThoseOfItsSatellites(): void
    {
        $history = $this->history(Post::class, 1);

        $byEntity = [];
        foreach ($history as $entry) {
            $byEntity[$entry->entity][] = $entry->type.($entry->rootPath ? ' via '.$entry->rootPath : '');
        }

        // post #1: insert, author assigned, two tags attached
        $this->assertSame(['associate', 'associate', 'update', 'insert'], $byEntity[Post::class]);
        // comment #1 was attached to post #1 in transaction #3
        $this->assertSame(['update via post'], $byEntity[Comment::class]);
    }

    public function testHistoryIsSortedMostRecentFirst(): void
    {
        $history = $this->history(Author::class, 1);
        $keys = \array_map(static fn (Entry $entry): string => $entry->getSortKey(), $history);

        $sorted = $keys;
        rsort($sorted);
        $this->assertSame($sorted, $keys);
    }

    public function testOnlyTheRoleOfTheRootIsChecked(): void
    {
        $this->provider->getAuditor()->getConfiguration()->setRoleChecker(
            static fn (string $entity): bool => Comment::class !== $entity
        );

        $entities = array_unique(\array_map(static fn (Entry $entry): ?string => $entry->entity, $this->history(Post::class, 1)));
        $this->assertSame([Comment::class, Post::class], $this->sorted($entities), 'The history of a root reads the models indexed under it.');

        $found = $this->reader()->find(new EntryCriteria(rootClass: Post::class, rootId: '1'), 100)->entries;
        $this->assertSame([Post::class], $this->sorted(\array_map(static fn (Entry $entry): ?string => $entry->entity, $found)), 'find() skips the models the user cannot read.');

        $this->expectException(AccessDeniedException::class);
        $this->history(Comment::class, 1);
    }

    public function testPathThroughSeveralRelations(): void
    {
        $comments = $this->history(Author::class, 1, ['post.author']);

        $this->assertCount(1, $comments);
        $this->assertSame(Comment::class, $comments[0]->entity);
        $this->assertSame('post.author', $comments[0]->rootPath);
        $this->assertSame('1', $comments[0]->objectId);
    }

    public function testPivotChangesAreIndexedUnderTheRootsOfTheParent(): void
    {
        $history = $this->history(Author::class, 1, ['author']);
        $types = \array_map(static fn (Entry $entry): string => $entry->entity.' '.$entry->type, $history);

        // post #1 and post #2 were assigned to author #1, then post #1 got two tags
        $this->assertCount(2, array_keys($types, Post::class.' update', true));
        $this->assertCount(2, array_keys($types, Post::class.' associate', true));
    }

    public function testAnUpdateBelongsToTheRootItLeavesAndToTheRootItJoins(): void
    {
        $comment = Comment::find(1);
        $comment->post_id = 3;
        $comment->save();

        $left = $this->commentEntries(Post::class, 1);
        $joined = $this->commentEntries(Post::class, 3);

        $this->assertSame(['update', 'update'], array_column($left, 'type'));
        $this->assertSame(['3', '1'], array_column($left, 'post'));
        $this->assertSame('3', $joined[0]['post']);
    }

    public function testAStaleLoadedRelationIsNotFollowed(): void
    {
        $comment = Comment::with('post')->find(1);
        $this->assertInstanceOf(Comment::class, $comment);
        $this->assertTrue($comment->relationLoaded('post'));

        // the loaded post (#1) is not the one the new foreign key designates
        $comment->post_id = 3;
        $comment->save();

        $joined = array_filter(
            $this->history(Post::class, 3, ['post']),
            static fn (Entry $entry): bool => '1' === $entry->objectId
        );
        $this->assertCount(1, $joined);
        $this->assertSame('3', $this->commentEntries(Post::class, 1)[0]['post']);
    }

    public function testAnInvalidRootPathIsRejected(): void
    {
        $this->setRoots(Comment::class, ['post..author']);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid audit root path');

        $comment = Comment::find(1);
        $comment->body = 'changed';
        $comment->save();
    }

    public function testANullForeignKeyIsSkipped(): void
    {
        $comment = new Comment();
        $comment->body = 'No post yet';
        $comment->author = 'Yoda';
        $comment->created_at = new \DateTimeImmutable();
        $comment->save();

        $this->assertSame(0, Manager::table('audit_root')->where('audit_table', 'comments_audit')->where('object_id', (string) $comment->getKey())->count());
    }

    public function testARemovalIsIndexedUnderItsRoots(): void
    {
        Comment::find(2)->delete();

        $entries = $this->history(Post::class, 3, ['post']);
        $this->assertSame(TransactionType::REMOVE, $entries[0]->type);
        $this->assertSame('2', $entries[0]->objectId);
    }

    public function testARootIsIndexedOncePerTransaction(): void
    {
        $this->getDefaultConnection()->transaction(static function (): void {
            $comment = Comment::find(3);
            $comment->body = 'first change';
            $comment->save();
            $comment->body = 'second change';
            $comment->save();
        });

        $rows = Manager::table('audit_root')
            ->where('audit_table', 'comments_audit')
            ->where('object_id', '3')
            ->where('root_path', 'post')
            ->get()
        ;

        // one row for transaction #3 and one for this transaction, however many entries it has
        $this->assertCount(2, $rows);
        // comments #2 and #3 attached in transaction #3, then the two updates of comment #3
        $this->assertCount(4, $this->history(Post::class, 3, ['post']));
    }

    public function testRootsDoNotTriggerTheLazyLoadingPrevention(): void
    {
        Model::preventLazyLoading();

        $comment = Comment::find(1);
        $comment->body = 'Lazy loading is prevented';
        $comment->save();

        $this->assertFalse($comment->relationLoaded('post'));
        $this->assertSame('Lazy loading is prevented', $this->history(Author::class, 1, ['post.author'])[0]->getDiffs()['body']['new']);
    }

    public function testGlobalScopesDoNotHideTheRoot(): void
    {
        Post::addGlobalScope('hide_all', static fn (Builder $query): Builder => $query->whereRaw('1 = 0'));

        try {
            $comment = Comment::findOrFail(1);
            $comment->body = 'The post is out of scope';
            $comment->save();
        } finally {
            Model::clearBootedModels();
        }

        $this->assertSame('The post is out of scope', $this->history(Post::class, 1, ['post'])[0]->getDiffs()['body']['new']);
    }

    public function testRootsOfARolledBackNestedTransactionAreForgotten(): void
    {
        $connection = Manager::connection();

        $connection->transaction(static function () use ($connection): void {
            $comment = Comment::findOrFail(1);
            $comment->body = 'Kept';
            $comment->save();

            try {
                $connection->transaction(static function () use ($comment): never {
                    // the comment joins post #3, in a transaction that is rolled back
                    $comment->post_id = 3;
                    $comment->save();

                    throw new \RuntimeException('rollback');
                });
            } catch (\RuntimeException) {
            }
        });

        $kept = $this->history(Post::class, 1, ['post'])[0];
        $this->assertSame('Kept', $kept->getDiffs()['body']['new']);
        $this->assertSame([], Manager::table('audit_root')->where('root_id', '3')->where('transaction_id', $kept->transactionId)->get()->all());
    }

    public function testRootFilterOnAQuery(): void
    {
        $entries = $this->reader()->createQuery(Comment::class, ['root' => [Post::class, 3], 'page_size' => null])->execute();

        $this->assertSame(['3', '2'], \array_map(static fn (Entry $entry): string => $entry->objectId, $entries));
        $this->assertSame(['post', 'post'], \array_map(static fn (Entry $entry): ?string => $entry->rootPath, $entries));
        $this->assertSame(2, $this->reader()->createQuery(Comment::class, ['root' => [Post::class, 3], 'page_size' => null])->count());
    }

    public function testRootFilterOfTheReadScope(): void
    {
        $this->configuration()->setReadScope(static function (Query $query): void {
            $query->addFilter(new RootFilter(Post::class, 3));
        });

        $entries = $this->reader()->createQuery(Comment::class, ['page_size' => null])->execute();

        $this->assertSame(['3', '2'], \array_map(static fn (Entry $entry): string => $entry->objectId, $entries));
        $this->assertSame(['post', 'post'], \array_map(static fn (Entry $entry): ?string => $entry->rootPath, $entries));
    }

    public function testPayloadCarriesTheRoots(): void
    {
        $roots = null;
        $this->provider->getAuditor()->getEventDispatcher()->addListener(
            LifecycleEvent::class,
            static function (LifecycleEvent $event) use (&$roots): void {
                $roots = $event->getPayload()['roots'] ?? null;
            },
            1_000,
        );

        $comment = Comment::find(1);
        $comment->body = 'changed';
        $comment->save();

        $this->assertSame([
            ['root_class' => Post::class, 'root_id' => '1', 'root_path' => 'post'],
            ['root_class' => Author::class, 'root_id' => '1', 'root_path' => 'post.author'],
        ], $roots);
    }

    public function testAPathMustFollowSingleValuedRelations(): void
    {
        $this->setRoots(Tag::class, ['nope']);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('is not a relation');

        $tag = Tag::find(1);
        $tag->title = 'changed';
        $tag->save();
    }

    public function testAPathCannotFollowACollection(): void
    {
        $this->setRoots(Post::class, ['comments']);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('not a single-valued relation');

        $post = Post::find(1);
        $post->title = 'changed';
        $post->save();
    }

    public function testTheRootResolverAddsRoots(): void
    {
        $this->configuration()->setRootResolver(static fn (Model $model): array => $model instanceof Tag ? ['curator' => Author::findOrFail(2), 'none' => null] : []);

        $tag = Tag::findOrFail(1);
        $tag->title = 'changed';
        $tag->save();

        $entries = $this->history(Author::class, 2, ['curator']);
        $this->assertCount(1, $entries);
        $this->assertSame(Tag::class, $entries[0]->entity);
        $this->assertSame(0, Manager::table('audit_root')->where('root_path', 'none')->count());
    }

    public function testTheRootResolverAddsRootsToTheRootPaths(): void
    {
        $this->configuration()->setRootResolver(static fn (): array => ['curator' => Author::findOrFail(2)]);

        $comment = Comment::findOrFail(1);
        $comment->body = 'changed';
        $comment->save();

        $paths = Manager::table('audit_root')->where('audit_table', 'comments_audit')->where('object_id', '1')->orderBy('root_path')->pluck('root_path')->unique()->values()->all();
        $this->assertSame(['curator', 'post', 'post.author'], $paths);
    }

    public function testARootOfTheResolverSavedLaterInTheTransactionIsIndexed(): void
    {
        $curator = new Author();
        $curator->fullname = 'Saved later';
        $curator->email = 'later@example.com';
        $this->configuration()->setRootResolver(static fn (Model $model): array => $model instanceof Tag ? ['curator' => $curator] : []);

        $this->getDefaultConnection()->transaction(static function () use ($curator): void {
            $tag = Tag::findOrFail(1);
            $tag->title = 'changed';
            $tag->save();

            $curator->save();
        });

        $this->assertCount(1, $this->history(Author::class, (int) $curator->getKey(), ['curator']));
    }

    public function testARootOfTheResolverThatIsNeverSavedIsSkipped(): void
    {
        $this->configuration()->setRootResolver(static fn (Model $model): array => $model instanceof Tag ? ['curator' => new Author()] : []);
        $payload = null;
        $this->provider->getAuditor()->getEventDispatcher()->addListener(
            LifecycleEvent::class,
            static function (LifecycleEvent $event) use (&$payload): void {
                $payload = $event->getPayload();
            },
            1_000,
        );

        $tag = Tag::findOrFail(1);
        $tag->title = 'changed';
        $tag->save();

        $this->assertIsArray($payload);
        $this->assertArrayNotHasKey('roots', $payload);
        $this->assertSame(0, Manager::table('audit_root')->where('root_path', 'curator')->count());
        $this->assertSame('changed', $this->reader()->createQuery(Tag::class, ['object_id' => 1])->execute()[0]->getDiffs()['title']['new']);
    }

    public function testTheRootResolverRunsBeforeARemoval(): void
    {
        $this->configuration()->setRootResolver(static fn (Model $model): array => $model instanceof Tag ? ['self' => Tag::find($model->getKey())] : []);

        Tag::findOrFail(2)->delete();

        $entries = $this->history(Tag::class, 2, ['self']);
        $this->assertSame(TransactionType::REMOVE, $entries[0]->type);

        // the entries of the root itself are listed once, though they are also indexed under it
        $history = $this->history(Tag::class, 2);
        $ids = \array_map(static fn (Entry $entry): ?int => $entry->id, $history);
        $this->assertSame(array_values(array_unique($ids)), $ids);
        $this->assertSame([TransactionType::REMOVE, TransactionType::INSERT], \array_map(static fn (Entry $entry): string => $entry->type, $history));
    }

    /**
     * @return list<array{type: string, post: string}>
     */
    private function commentEntries(string $rootClass, int $rootId): array
    {
        return \array_map(
            static fn (Entry $entry): array => ['type' => $entry->type, 'post' => (string) ($entry->getDiffs()['post_id']['new'] ?? '')],
            $this->history($rootClass, $rootId, ['post'])
        );
    }

    /**
     * @param list<string> $roots
     */
    private function setRoots(string $entity, array $roots): void
    {
        $entities = $this->configuration()->getEntities();
        $entities[$entity]['roots'] = $roots;
        $this->configuration()->setEntities($entities);
    }

    private function configuration(): Configuration
    {
        $configuration = $this->provider->getConfiguration();
        $this->assertInstanceOf(Configuration::class, $configuration);

        return $configuration;
    }

    private function reader(): Reader
    {
        return new Reader($this->provider);
    }

    /**
     * Entries of the history of a root, most recent first.
     *
     * @param list<string> $paths
     *
     * @return list<Entry>
     */
    private function history(string $rootClass, int|string $rootId, array $paths = []): array
    {
        return iterator_to_array($this->reader()->createRootQuery($rootClass, $rootId, ['paths' => $paths])->iterate(), false);
    }

    /**
     * @param array<?string> $values
     *
     * @return list<?string>
     */
    private function sorted(array $values): array
    {
        $values = array_values(array_unique($values));
        sort($values);

        return $values;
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
}
