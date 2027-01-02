<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Eloquent\Tests\Auditing\Root;

use DH\Auditor\Exception\InvalidArgumentException;
use DH\Auditor\Provider\Eloquent\Auditing\Root\RootIndexRebuilder;
use DH\Auditor\Provider\Eloquent\Configuration;
use DH\Auditor\Provider\Eloquent\Persistence\Schema\SchemaManager;
use DH\Auditor\Provider\Eloquent\Tests\Fixtures\Model\Author;
use DH\Auditor\Provider\Eloquent\Tests\Fixtures\Model\Comment;
use DH\Auditor\Provider\Eloquent\Tests\Fixtures\Model\Note;
use DH\Auditor\Provider\Eloquent\Tests\Fixtures\Model\Post;
use DH\Auditor\Provider\Eloquent\Tests\Fixtures\Model\SharedComment;
use DH\Auditor\Provider\Eloquent\Tests\Fixtures\Model\Tag;
use DH\Auditor\Provider\Eloquent\Tests\Traits\Schema\BlogSchemaSetupTrait;
use Illuminate\Database\Capsule\Manager;
use Illuminate\Database\Schema\Blueprint;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[Small]
final class RootIndexRebuilderTest extends TestCase
{
    use BlogSchemaSetupTrait;

    public function testARebuildWritesTheRowsWrittenWhenTheChangesWereRecorded(): void
    {
        // comment #1 leaves post #1 for post #3, post #3 moves from author #2 to author #1, comment #3 is removed
        $comment = Comment::findOrFail(1);
        $comment->post_id = 3;
        $comment->save();

        $post = Post::findOrFail(3);
        $post->author_id = 1;
        $post->save();

        $comment = Comment::findOrFail(2);
        $comment->body = 'Under author #1 now';
        $comment->save();

        Comment::findOrFail(3)->delete();

        // two entries of the same comment in one transaction: one row per root
        $this->getDefaultConnection()->transaction(static function (): void {
            $comment = Comment::findOrFail(2);
            $comment->body = 'First change';
            $comment->save();
            $comment->body = 'Second change';
            $comment->save();
        });

        $written = $this->indexRows();
        $this->assertNotEmpty($written);

        Manager::table('audit_root')->delete();
        $results = $this->rebuilder()->rebuild();

        $this->assertSame($written, $this->indexRows());
        $this->assertSame(['comments_audit', 'posts_audit'], $this->sortedKeys($results));
        $this->assertSame(\count($written), $results['comments_audit']['rows'] + $results['posts_audit']['rows']);
        $this->assertSame(Manager::table('comments_audit')->count(), $results['comments_audit']['entries']);
        $this->assertSame(0, $results['comments_audit']['legacy']);
        $this->assertSame(0, $results['comments_audit']['unreadable']);
    }

    public function testARelationAfterTheFirstIsReadAsItWasWhenTheEntryWasWritten(): void
    {
        // post #3 belonged to author #2 when its comments were attached, then moves to author #1
        $post = Post::findOrFail(3);
        $post->author_id = 1;
        $post->save();

        Manager::table('audit_root')->delete();
        $this->rebuilder()->rebuild();

        $authors = Manager::table('audit_root')
            ->where('audit_table', 'comments_audit')
            ->where('root_path', 'post.author')
            ->whereIn('object_id', ['2', '3'])
            ->pluck('root_id')
            ->unique()
            ->all()
        ;
        $this->assertSame(['2'], array_values(\array_map(\strval(...), $authors)));
    }

    public function testARebuildCanBeRunAgain(): void
    {
        $results = $this->rebuilder()->rebuild();

        $this->assertSame(0, $results['comments_audit']['rows']);
        $this->assertSame(0, $results['posts_audit']['rows']);
    }

    public function testADryRunWritesNothing(): void
    {
        $count = Manager::table('audit_root')->count();
        Manager::table('audit_root')->delete();

        $results = $this->rebuilder()->rebuild(dryRun: true);

        $this->assertSame($count, $results['comments_audit']['rows'] + $results['posts_audit']['rows']);
        $this->assertSame(0, Manager::table('audit_root')->count());
    }

    public function testRowsAlreadyInTheIndexAreKept(): void
    {
        Manager::table('audit_root')->insert([
            'root_class' => Post::class,
            'root_id' => '4',
            'root_path' => 'post',
            'audit_table' => 'comments_audit',
            'object_id' => '1',
            'transaction_id' => '01JFAKE0000000000000000000',
            'created_at' => '2020-01-01 00:00:00',
        ]);

        $this->rebuilder()->rebuild();

        $this->assertSame(1, Manager::table('audit_root')->where('transaction_id', '01JFAKE0000000000000000000')->count());
    }

    public function testOnlyTheGivenModelsAreRebuilt(): void
    {
        Manager::table('audit_root')->delete();

        $results = $this->rebuilder()->rebuild([Comment::class]);

        $this->assertSame(['comments_audit'], array_keys($results));
        $this->assertSame(0, Manager::table('audit_root')->where('audit_table', 'posts_audit')->count());
        $this->assertGreaterThan(0, Manager::table('audit_root')->where('audit_table', 'comments_audit')->count());
    }

    public function testAnUnknownModelIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Unknown audited entities: App\Nope.');

        $this->rebuilder()->rebuild(['App\Nope']);
    }

    public function testNothingIsRebuiltWithoutRootPaths(): void
    {
        $this->setRoots(Post::class, []);
        $this->setRoots(Comment::class, []);

        $this->assertSame([], $this->rebuilder()->rebuild());
    }

    public function testRootsOfTheRootResolverAreNotReplayed(): void
    {
        $this->setRoots(Post::class, []);
        $this->setRoots(Comment::class, []);
        $this->configuration()->setRootResolver(static fn (): array => ['owner' => Author::findOrFail(2)]);

        $this->assertSame([], $this->rebuilder()->rebuild());
    }

    public function testLegacyEntriesAreSkipped(): void
    {
        Manager::table('audit_root')->delete();
        Manager::table('comments_audit')->update(['schema_version' => 1]);

        $results = $this->rebuilder()->rebuild([Comment::class]);

        $this->assertSame($results['comments_audit']['entries'], $results['comments_audit']['legacy']);
        $this->assertSame(0, $results['comments_audit']['rows']);
    }

    public function testEntriesWithoutTransactionIdAreSkipped(): void
    {
        Manager::table('audit_root')->delete();
        Manager::table('comments_audit')->update(['transaction_id' => '']);

        $results = $this->rebuilder()->rebuild([Comment::class]);

        $this->assertSame($results['comments_audit']['entries'], $results['comments_audit']['legacy']);
    }

    public function testUnreadableDiffsAreCounted(): void
    {
        Manager::table('audit_root')->delete();
        Manager::table('comments_audit')->where('object_id', '2')->where('type', 'update')->update(['diffs' => '42']);
        Manager::table('posts_audit')->where('object_id', '1')->where('type', 'update')->update(['diffs' => '"a string"']);
        // the diffs of a legacy entry are only read for its foreign keys: it counts as legacy
        $this->insertEntry('posts_audit', '2', ['@source' => []], null, '2000-01-01 00:00:00', 1);
        Manager::table('posts_audit')->where('schema_version', 1)->update(['diffs' => '42']);

        $results = $this->rebuilder()->rebuild();

        // the post entry is read through the path "post.author" of the comments, and again for the posts themselves
        $this->assertSame(2, $results['comments_audit']['unreadable']);
        $this->assertSame(1, $results['posts_audit']['unreadable']);
        $this->assertSame(1, $results['posts_audit']['legacy']);
        $this->assertSame(0, Manager::table('audit_root')->where('audit_table', 'comments_audit')->where('object_id', '2')->count());
    }

    public function testALabelledForeignKeyIsReplayed(): void
    {
        $entry = Manager::table('comments_audit')->where('object_id', '1')->where('type', 'update')->first();
        $this->assertInstanceOf(\stdClass::class, $entry);
        $diffs = json_decode((string) $entry->diffs, true);
        $diffs['changes']['post_id']['new'] = ['value' => 1, 'label' => 'First post'];
        Manager::table('comments_audit')->where('id', $entry->id)->update(['diffs' => json_encode($diffs)]);
        Manager::table('audit_root')->delete();

        $this->rebuilder()->rebuild([Comment::class]);

        $this->assertSame(1, Manager::table('audit_root')->where('object_id', '1')->where('root_path', 'post')->where('root_id', '1')->count());
    }

    public function testAMaskedForeignKeyIsNotReplayed(): void
    {
        $entities = $this->configuration()->getEntities();
        $entities[Comment::class]['masks'] = ['post_id' => 'hidden'];
        $this->configuration()->setEntities($entities);
        Manager::table('audit_root')->delete();

        $results = $this->rebuilder()->rebuild([Comment::class]);

        $this->assertSame(0, $results['comments_audit']['rows']);
    }

    public function testAPathThroughAHasOneRelationIsNotReplayed(): void
    {
        $this->setRoots(Post::class, ['latestComment']);
        Manager::table('audit_root')->delete();

        $results = $this->rebuilder()->rebuild([Post::class]);

        $this->assertSame(0, $results['posts_audit']['rows']);
    }

    public function testAPathThroughAnUnauditedModelIsNotReplayed(): void
    {
        $entities = $this->configuration()->getEntities();
        unset($entities[Post::class]);
        $this->configuration()->setEntities($entities);
        Manager::table('audit_root')->delete();

        $this->rebuilder()->rebuild([Comment::class]);

        $this->assertSame(0, Manager::table('audit_root')->where('root_path', 'post.author')->count());
        $this->assertGreaterThan(0, Manager::table('audit_root')->where('root_path', 'post')->count());
    }

    public function testAModelOfASharedAuditTableIsReadFromTheSourceOfItsDiffs(): void
    {
        // a second model on the comments table, without roots, writes to the same audit table
        $entities = $this->configuration()->getEntities();
        $entities[SharedComment::class] = ['enabled' => true];
        $this->configuration()->setEntities($entities);

        $shared = SharedComment::findOrFail(1);
        $shared->body = 'Through another model';
        $shared->save();

        Manager::table('audit_root')->delete();
        $this->rebuilder()->rebuild([Comment::class]);

        $sharedEntry = Manager::table('comments_audit')->orderByDesc('id')->value('transaction_id');
        $this->assertSame(0, Manager::table('audit_root')->where('transaction_id', $sharedEntry)->count());
        $this->assertGreaterThan(0, Manager::table('audit_root')->where('audit_table', 'comments_audit')->count());
    }

    public function testMorphToAndOwnerKeyRelationsAreReplayed(): void
    {
        $this->createNotes(['notable', 'titledPost', 'titledPost.author']);

        $note = Note::create(['body' => 'On a post', 'notable_type' => Post::class, 'notable_id' => 1, 'post_title' => 'Second post']);
        // only the morph type changes: the note leaves post #1 for author #1
        $note->notable_type = Author::class;
        $note->save();
        $note->notable_id = 2;
        $note->save();

        $written = $this->indexRows('notes_audit');
        $roots = \array_map(static fn (array $row): string => $row[0].'#'.$row[1].' '.$row[2], $written);
        // insert: post #1, post #2 (by its title) and its author #1; the type change: author #1 and post #1 it leaves
        $this->assertCount(2, array_keys($roots, Post::class.'#1 notable', true));
        $this->assertCount(2, array_keys($roots, Author::class.'#1 notable', true));
        $this->assertContains(Author::class.'#2 notable', $roots);
        $this->assertContains(Post::class.'#2 titledPost', $roots);
        $this->assertContains(Author::class.'#1 titledPost.author', $roots);

        Manager::table('audit_root')->where('audit_table', 'notes_audit')->delete();
        $this->rebuilder()->rebuild([Note::class]);

        $this->assertSame($written, $this->indexRows('notes_audit'));
    }

    public function testAnOwnerKeyThatDesignatesNoRowIsNotIndexed(): void
    {
        $this->createNotes(['titledPost']);

        Note::create(['body' => 'On a post', 'post_title' => 'Second post']);
        Post::findOrFail(2)->forceDelete();
        Manager::table('audit_root')->where('audit_table', 'notes_audit')->delete();

        $results = $this->rebuilder()->rebuild([Note::class]);

        $this->assertSame(0, $results['notes_audit']['rows']);
    }

    public function testAnEntryWithoutSourceIsReadAsTheOnlyModelOfItsTable(): void
    {
        $entry = Manager::table('comments_audit')->where('object_id', '1')->where('type', 'update')->first();
        $this->assertInstanceOf(\stdClass::class, $entry);
        $diffs = json_decode((string) $entry->diffs, true);
        unset($diffs['source']);
        Manager::table('comments_audit')->where('id', $entry->id)->update(['diffs' => json_encode($diffs)]);
        Manager::table('audit_root')->delete();

        $this->rebuilder()->rebuild([Comment::class]);

        $this->assertSame(1, Manager::table('audit_root')->where('audit_table', 'comments_audit')->where('object_id', '1')->where('root_path', 'post')->count());
    }

    public function testAPathThatIsNotARelationAnyMoreIsNotReplayed(): void
    {
        $this->setRoots(Comment::class, ['nope', 'post.nope']);
        Manager::table('audit_root')->delete();

        $results = $this->rebuilder()->rebuild([Comment::class]);

        $this->assertSame(0, $results['comments_audit']['rows']);
    }

    public function testModelsWithoutAuditTableAreLeftOut(): void
    {
        $this->provider = $this->createEloquentProvider($this->createProviderConfiguration(['skip_disabled_entities' => true]));
        $this->configuration()->setEntities([
            Author::class => ['enabled' => true],
            Post::class => ['enabled' => false, 'roots' => ['author']],
            Comment::class => ['enabled' => true, 'roots' => ['post', 'post.author']],
        ]);
        Manager::table('audit_root')->delete();

        $results = $this->rebuilder()->rebuild();

        // posts have no audit table: neither rebuilt nor read through the path "post.author"
        $this->assertSame(['comments_audit'], array_keys($results));
        $this->assertSame(0, Manager::table('audit_root')->where('root_path', 'post.author')->count());
        $this->assertGreaterThan(0, Manager::table('audit_root')->where('root_path', 'post')->count());
    }

    public function testAMorphTypeOfAClassThatIsGoneIsNotReplayed(): void
    {
        $this->createNotes(['notable']);
        Note::create(['body' => 'On a post', 'notable_type' => Post::class, 'notable_id' => 1]);

        $entry = Manager::table('notes_audit')->first();
        $this->assertInstanceOf(\stdClass::class, $entry);
        $diffs = json_decode((string) $entry->diffs, true);
        $diffs['changes']['notable_type']['new'] = 'App\Models\Gone';
        Manager::table('notes_audit')->where('id', $entry->id)->update(['diffs' => json_encode($diffs)]);
        Manager::table('audit_root')->where('audit_table', 'notes_audit')->delete();

        $results = $this->rebuilder()->rebuild([Note::class]);

        $this->assertSame(0, $results['notes_audit']['rows']);
    }

    public function testTheForeignKeysOfLegacyEntriesAreRead(): void
    {
        // comment #2 and post #3 were attached before the upgrade to schema v2: only legacy entries hold their keys
        // (another model writes to the audit table of the comments: the class is read from the legacy "@source")
        $entities = $this->configuration()->getEntities();
        $entities[SharedComment::class] = ['enabled' => true];
        $this->configuration()->setEntities($entities);
        Manager::table('comments_audit')->where('object_id', '2')->delete();
        Manager::table('posts_audit')->where('object_id', '3')->delete();
        $this->insertEntry('comments_audit', '2', ['@source' => ['class' => Comment::class, 'id' => 2], 'post_id' => ['new' => 3]], null, '2000-01-01 00:00:00', 1);
        $this->insertEntry('posts_audit', '3', ['@source' => ['class' => Post::class, 'id' => 3], 'author_id' => ['old' => null, 'new' => 2]], null, '2000-01-01 00:00:00', 1);
        $this->insertEntry('comments_audit', '2', ['source' => ['class' => Comment::class, 'id' => 2], 'changes' => ['body' => ['old' => 'a', 'new' => 'b']]], '01JLEGACY00000000000000000', '2099-01-01 00:00:00');
        Manager::table('audit_root')->delete();

        $results = $this->rebuilder()->rebuild([Comment::class]);

        $this->assertSame(1, $results['comments_audit']['legacy']);
        $this->assertSame(
            [Author::class.'#2 post.author', Post::class.'#3 post'],
            $this->rootsOf('01JLEGACY00000000000000000'),
        );
    }

    public function testModelsOfASharedAuditTableKeepTheirOwnForeignKeys(): void
    {
        // a second model writes entries with the same object id to the audit tables of the comments and the posts
        $entities = $this->configuration()->getEntities();
        $entities[SharedComment::class] = ['enabled' => true, 'roots' => ['post']];
        $this->configuration()->setEntities($entities);
        $this->insertEntry('comments_audit', '2', ['source' => ['class' => SharedComment::class, 'id' => 2], 'changes' => ['post_id' => ['old' => null, 'new' => 4]]], '01JSHARED10000000000000000', '2099-01-01 00:00:00');
        $this->insertEntry('posts_audit', '3', ['source' => ['class' => 'App\Models\OtherPost', 'id' => 3], 'changes' => ['author_id' => ['old' => null, 'new' => 3]]], '01JSHARED20000000000000000', '2099-01-01 00:00:00');
        $this->insertEntry('comments_audit', '2', ['source' => ['class' => Comment::class, 'id' => 2], 'changes' => ['body' => ['old' => 'a', 'new' => 'b']]], '01JSHARED30000000000000000', '2099-01-02 00:00:00');
        Manager::table('audit_root')->delete();

        $this->rebuilder()->rebuild();

        $this->assertSame([Post::class.'#4 post'], $this->rootsOf('01JSHARED10000000000000000'));
        $this->assertSame([Author::class.'#2 post.author', Post::class.'#3 post'], $this->rootsOf('01JSHARED30000000000000000'));
    }

    public function testAnEntryWithoutSourceIsLeftOutOfATableSharedByOtherModels(): void
    {
        $entities = $this->configuration()->getEntities();
        $entities[SharedComment::class] = ['enabled' => true];
        $this->configuration()->setEntities($entities);
        $this->insertEntry('comments_audit', '2', ['changes' => ['body' => ['old' => 'a', 'new' => 'b']]], '01JNOSOURCE000000000000000', '2099-01-01 00:00:00');
        $this->insertEntry('comments_audit', '2', ['@source' => ['class' => SharedComment::class, 'id' => 2], 'body' => ['new' => 'b']], null, '2000-01-01 00:00:00', 1);
        Manager::table('audit_root')->delete();

        $results = $this->rebuilder()->rebuild([Comment::class]);

        $this->assertSame([], $this->rootsOf('01JNOSOURCE000000000000000'));
        // a legacy entry of a model that is not rebuilt is still counted
        $this->assertSame(1, $results['comments_audit']['legacy']);
    }

    public function testRowsAreWrittenByChunks(): void
    {
        // 300 comments, changed twice in one transaction: 600 rows, more than a chunk, once per object and root
        $this->getDefaultConnection()->transaction(static function (): void {
            for ($i = 0; $i < 300; ++$i) {
                $comment = Comment::create(['body' => 'Comment '.$i, 'author' => 'Bulk', 'post_id' => 1]);
                $comment->body = 'Changed '.$i;
                $comment->save();
            }
        });
        $written = $this->indexRows('comments_audit');
        Manager::table('audit_root')->delete();

        $dryRun = $this->rebuilder()->rebuild([Comment::class], true);
        $results = $this->rebuilder()->rebuild([Comment::class]);

        $this->assertSame(\count($written), $dryRun['comments_audit']['rows']);
        $this->assertSame(\count($written), $results['comments_audit']['rows']);
        $this->assertSame($written, $this->indexRows('comments_audit'));
    }

    /**
     * Rows of the index, sorted, without created_at (its format depends on the platform).
     *
     * @return list<list<string>>
     */
    private function indexRows(?string $auditTable = null): array
    {
        $query = Manager::table('audit_root')->select(['root_class', 'root_id', 'root_path', 'audit_table', 'object_id', 'transaction_id']);
        if (null !== $auditTable) {
            $query->where('audit_table', $auditTable);
        }

        $rows = \array_map(
            static fn (object $row): array => \array_map(\strval(...), array_values((array) $row)),
            $query->get()->all()
        );
        sort($rows);

        return $rows;
    }

    /**
     * @param array<string, mixed> $array
     *
     * @return list<string>
     */
    private function sortedKeys(array $array): array
    {
        $keys = array_keys($array);
        sort($keys);

        return $keys;
    }

    /**
     * @param array<string, mixed> $diffs
     */
    private function insertEntry(string $auditTable, string $objectId, array $diffs, ?string $transactionId, string $createdAt, int $schemaVersion = 2): void
    {
        Manager::table($auditTable)->insert([
            'schema_version' => $schemaVersion,
            'type' => 'update',
            'object_id' => $objectId,
            'transaction_id' => $transactionId,
            'diffs' => json_encode($diffs, JSON_THROW_ON_ERROR),
            'created_at' => $createdAt,
        ]);
    }

    /**
     * Roots indexed for the entries of a transaction, as "Class#id path", sorted.
     *
     * @return list<string>
     */
    private function rootsOf(string $transactionId): array
    {
        $roots = \array_map(
            static fn (object $row): string => $row->root_class.'#'.$row->root_id.' '.$row->root_path,
            Manager::table('audit_root')->where('transaction_id', $transactionId)->get()->all()
        );
        sort($roots);

        return $roots;
    }

    /**
     * @param list<string> $roots
     */
    private function createNotes(array $roots): void
    {
        Manager::schema()->create('notes', static function (Blueprint $table): void {
            $table->increments('id');
            $table->text('body');
            $table->string('notable_type')->nullable();
            $table->unsignedInteger('notable_id')->nullable();
            $table->string('post_title')->nullable();
        });
        $entities = $this->configuration()->getEntities();
        $entities[Note::class] = ['enabled' => true, 'roots' => $roots];
        $this->configuration()->setEntities($entities);
        new SchemaManager($this->provider)->updateAuditSchema();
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

    private function rebuilder(): RootIndexRebuilder
    {
        return new RootIndexRebuilder($this->provider);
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
