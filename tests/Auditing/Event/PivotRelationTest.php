<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Eloquent\Tests\Auditing\Event;

use DH\Auditor\Model\Entry;
use DH\Auditor\Model\TransactionType;
use DH\Auditor\Provider\Eloquent\Configuration;
use DH\Auditor\Provider\Eloquent\Persistence\Reader\Reader;
use DH\Auditor\Provider\Eloquent\Tests\Fixtures\Model\Comment;
use DH\Auditor\Provider\Eloquent\Tests\Fixtures\Model\Post;
use DH\Auditor\Provider\Eloquent\Tests\Fixtures\Model\PostCommentPivot;
use DH\Auditor\Provider\Eloquent\Tests\Fixtures\Model\PostTagPivot;
use DH\Auditor\Provider\Eloquent\Tests\Fixtures\Model\Tag;
use DH\Auditor\Provider\Eloquent\Tests\Traits\Schema\SchemaSetupTrait;
use Illuminate\Database\Capsule\Manager;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;

/**
 * The associate / dissociate entries of a pivot model record the relation they were made through (source.field) and
 * the label of the related model (target.label).
 *
 * @internal
 */
#[Small]
final class PivotRelationTest extends TestCase
{
    use SchemaSetupTrait;

    public function testAttachRecordsTheRelationAndTheLabelOfTheTarget(): void
    {
        [$post, $tag] = [$this->post('Hello'), $this->tag('php')];

        $post->tags()->attach($tag->id);

        $diffs = $this->lastEntry(Post::class, TransactionType::ASSOCIATE)->getDiffs();
        $this->assertSame('tags', $diffs['source']['field']);
        $this->assertSame('Hello', $diffs['source']['label']);
        $this->assertSame($tag->id, $diffs['target']['id']);
        $this->assertSame('php', $diffs['target']['label']);
        $this->assertNull($diffs['target']['field']);
        $this->assertSame('post_tag', $diffs['join_table']);
    }

    public function testDetachSyncAndToggleRecordTheRelation(): void
    {
        [$post, $php, $laravel] = [$this->post('Hello'), $this->tag('php'), $this->tag('laravel')];
        $post->tags()->attach([$php->id, $laravel->id]);

        $post->tags()->detach($php->id);
        $post->tags()->sync([$php->id]);
        $post->tags()->toggle([$php->id]);

        $entries = $this->entries(Post::class);
        $this->assertSame(
            [
                ['associate', 'tags', 'php'],
                ['associate', 'tags', 'laravel'],
                ['dissociate', 'tags', 'php'],
                // sync() detaches first
                ['dissociate', 'tags', 'laravel'],
                ['associate', 'tags', 'php'],
                ['dissociate', 'tags', 'php'],
            ],
            \array_map(static fn (Entry $entry): array => [$entry->type, $entry->getDiffSource()['field'] ?? null, $entry->getDiffTarget()['label'] ?? null], $entries),
        );
    }

    public function testTheInverseSideRecordsItsOwnRelation(): void
    {
        [$post, $tag] = [$this->post('Hello'), $this->tag('php')];

        $tag->posts()->attach($post->id);

        $diffs = $this->lastEntry(Tag::class, TransactionType::ASSOCIATE)->getDiffs();
        $this->assertSame('posts', $diffs['source']['field']);
        $this->assertSame('php', $diffs['source']['label']);
        $this->assertSame('Hello', $diffs['target']['label']);
        $this->assertSame([], $this->entries(Post::class, TransactionType::ASSOCIATE));
    }

    public function testATargetHiddenByAGlobalScopeIsRead(): void
    {
        [$post, $tag] = [$this->post('Hello'), $this->tag('php')];
        $post->delete(); // soft delete: hidden by the SoftDeletes scope

        $tag->posts()->attach($post->id);

        $this->assertSame('Hello', $this->lastEntry(Tag::class, TransactionType::ASSOCIATE)->getDiffTarget()['label'] ?? null);
    }

    public function testTheTargetIsReadByTheRelatedKeyOfTheRelation(): void
    {
        Manager::schema()->create('post_tag_title', static function (Blueprint $table): void {
            $table->unsignedInteger('post_id');
            $table->string('tag_title', 255);
        });
        $post = $this->post('Hello');
        $two = $this->tag('placeholder');
        $one = $this->tag('placeholder');
        // the title of each tag is the primary key of the other one
        $two->update(['title' => (string) $one->id]);
        $one->update(['title' => (string) $two->id]);

        $post->tagsByTitle()->attach($one->title);
        // deleted in the same transaction: found among the models of the transaction, by its related key
        $this->getDefaultConnection()->transaction(static function () use ($post, $two): void {
            $post->tagsByTitle()->attach($two->title);
            $two->delete();
        });

        $this->assertSame(
            [$one->title, $two->title],
            \array_map(static fn (Entry $entry): ?string => $entry->getDiffTarget()['label'] ?? null, $this->entries(Post::class, TransactionType::ASSOCIATE)),
        );

        // a related model that no longer exists: its key is written under the name of the related key
        Tag::query()->whereKey($one->id)->toBase()->delete();
        $post->tagsByTitle()->detach($one->title);
        $target = $this->lastEntry(Post::class, TransactionType::DISSOCIATE)->getDiffTarget();
        $this->assertSame($one->title, $target['title'] ?? null);
        $this->assertSame('title', $target['pkName'] ?? null);
        $this->assertSame(Tag::class.'#'.$one->title, $target['label'] ?? null);
    }

    public function testEachRelationOfAModelIsRecordedUnderItsName(): void
    {
        $this->createPostCommentTable();
        [$post, $tag, $comment] = [$this->post('Hello'), $this->tag('php'), $this->comment()];

        $post->tags()->attach($tag->id);
        $post->featuredComments()->attach($comment->id);

        $this->assertSame(
            ['tags', 'featuredComments'],
            \array_map(static fn (Entry $entry): ?string => $entry->getDiffSource()['field'] ?? null, $this->entries(Post::class, TransactionType::ASSOCIATE)),
        );
    }

    public function testTheTargetOfAClassWithoutLabelIsNotRead(): void
    {
        $this->createPostCommentTable();
        [$post, $comment] = [$this->post('Hello'), $this->comment()];

        $connection = $this->getDefaultConnection();
        $connection->enableQueryLog();
        $post->featuredComments()->attach($comment->id);
        $queries = array_column($connection->getQueryLog(), 'query');
        $connection->disableQueryLog();

        $this->assertSame([], $this->selectsFrom($queries, 'comments'), 'Comment has no label: it is not read.');
        $this->assertSame(Comment::class.'#'.$comment->id, $this->lastEntry(Post::class, TransactionType::ASSOCIATE)->getDiffTarget()['label'] ?? null);
    }

    public function testTheEntityLabelResolverLabelsTheTarget(): void
    {
        $this->createPostCommentTable();
        [$post, $comment] = [$this->post('Hello'), $this->comment('Nice post')];
        $this->configuration()->setEntityLabelResolver(static fn (Model $model): ?string => $model instanceof Comment ? 'Comment: '.$model->getAttribute('body') : null);

        $post->featuredComments()->attach($comment->id);

        $this->assertSame('Comment: Nice post', $this->lastEntry(Post::class, TransactionType::ASSOCIATE)->getDiffTarget()['label'] ?? null);
    }

    public function testTheTargetsAreReadOncePerClass(): void
    {
        $post = $this->post('Hello');
        $tags = [$this->tag('php'), $this->tag('laravel'), $this->tag('auditor')];

        $connection = $this->getDefaultConnection();
        $connection->enableQueryLog();
        $connection->transaction(static function () use ($post, $tags): void {
            $post->tags()->attach(\array_map(static fn (Tag $tag): int => $tag->id, $tags));
        });
        $queries = array_column($connection->getQueryLog(), 'query');
        $connection->disableQueryLog();

        $this->assertCount(1, $this->selectsFrom($queries, 'tags'));
        $this->assertSame(
            ['php', 'laravel', 'auditor'],
            \array_map(static fn (Entry $entry): ?string => $entry->getDiffTarget()['label'] ?? null, $this->entries(Post::class, TransactionType::ASSOCIATE)),
        );
    }

    public function testATargetDeletedInTheSameTransactionKeepsItsLabel(): void
    {
        [$post, $tag] = [$this->post('Hello'), $this->tag('php')];
        $post->tags()->attach($tag->id);

        $this->getDefaultConnection()->transaction(static function () use ($post, $tag): void {
            $post->tags()->detach($tag->id);
            $tag->delete();
        });

        $this->assertSame('php', $this->lastEntry(Post::class, TransactionType::DISSOCIATE)->getDiffTarget()['label'] ?? null);
    }

    public function testATargetThatNoLongerExistsIsLabelledByItsKey(): void
    {
        [$post, $tag] = [$this->post('Hello'), $this->tag('php')];
        $post->tags()->attach($tag->id);

        // deleted without Eloquent: the transaction does not hold it
        $this->getDefaultConnection()->transaction(static function () use ($post, $tag): void {
            $post->tags()->detach($tag->id);
            Tag::query()->whereKey($tag->id)->toBase()->delete();
        });

        $this->assertSame(Tag::class.'#'.$tag->id, $this->lastEntry(Post::class, TransactionType::DISSOCIATE)->getDiffTarget()['label'] ?? null);
    }

    public function testAFailingEntityLabelResolverGivesTheKeyAsLabel(): void
    {
        $this->createPostCommentTable();
        [$post, $comment] = [$this->post('Hello'), $this->comment()];
        $this->configuration()->setEntityLabelResolver(static fn (Model $model): ?string => $model instanceof Comment ? throw new \RuntimeException('No label') : null);

        $this->getDefaultConnection()->transaction(static function () use ($post, $comment): void {
            $post->featuredComments()->attach($comment->id);
        });

        $this->assertSame(Comment::class.'#'.$comment->id, $this->lastEntry(Post::class, TransactionType::ASSOCIATE)->getDiffTarget()['label'] ?? null);
        $this->assertSame([$comment->id], $post->featuredComments()->pluck('comments.id')->all(), 'The change is committed.');
    }

    public function testAFailingReadOfTheTargetsGivesTheKeyAsLabel(): void
    {
        [$post, $tag] = [$this->post('Hello'), $this->tag('php')];
        Model::getEventDispatcher()?->listen('eloquent.retrieved: '.Tag::class, static fn (): never => throw new \RuntimeException('Not now'));

        $this->getDefaultConnection()->transaction(static function () use ($post, $tag): void {
            $post->tags()->attach($tag->id);
        });

        $this->assertSame(Tag::class.'#'.$tag->id, $this->lastEntry(Post::class, TransactionType::ASSOCIATE)->getDiffTarget()['label'] ?? null);
        $this->assertSame(1, $this->getDefaultConnection()->table('post_tag')->count(), 'The change is committed.');
    }

    /**
     * A failed statement aborts a PostgreSQL transaction: the read is made in a savepoint, so that the audit entries
     * and the change are still written.
     */
    public function testAFailingQueryOfTheTargetsLeavesTheTransactionUsable(): void
    {
        [$post, $tag] = [$this->post('Hello'), $this->tag('php')];
        Manager::schema()->drop('tags');

        $this->getDefaultConnection()->transaction(static function () use ($post, $tag): void {
            $post->tags()->attach($tag->id);
        });

        $this->assertSame(Tag::class.'#'.$tag->id, $this->lastEntry(Post::class, TransactionType::ASSOCIATE)->getDiffTarget()['label'] ?? null);
        $this->assertSame(1, $this->getDefaultConnection()->table('post_tag')->count(), 'The change is committed.');
    }

    public function testARelationIgnoredAsAColumnIsNotAudited(): void
    {
        $this->createPostCommentTable();
        $this->configuration()->setEntities([
            Post::class => ['enabled' => true, 'ignored_columns' => ['tags']],
            Tag::class => ['enabled' => true],
            Comment::class => ['enabled' => true],
        ]);
        [$post, $tag, $comment] = [$this->post('Hello'), $this->tag('php'), $this->comment()];

        $connection = $this->getDefaultConnection();
        $connection->enableQueryLog();
        $post->tags()->attach($tag->id);
        $post->featuredComments()->attach($comment->id);
        $post->tags()->detach($tag->id);
        $queries = array_column($connection->getQueryLog(), 'query');
        $connection->disableQueryLog();

        $this->assertSame([], $this->selectsFrom($queries, 'tags'), 'The targets of an ignored relation are not read.');
        $this->assertSame(
            [['associate', 'featuredComments']],
            \array_map(static fn (Entry $entry): array => [$entry->type, $entry->getDiffSource()['field'] ?? null], $this->entries(Post::class)),
        );
    }

    public function testAPivotSavedOutsideOfItsRelationHasNoRelation(): void
    {
        [$post, $tag] = [$this->post('Hello'), $this->tag('php')];

        PostTagPivot::fromAttributes($post, ['post_id' => $post->id, 'tag_id' => $tag->id], 'post_tag')
            ->setPivotKeys('post_id', 'tag_id')
            ->setRelatedModel(new Tag())
            ->save()
        ;

        $diffs = $this->lastEntry(Post::class, TransactionType::ASSOCIATE)->getDiffs();
        $this->assertNull($diffs['source']['field']);
        $this->assertSame('php', $diffs['target']['label']);
    }

    /**
     * A pivot saved by a listener while a relation attaches is not taken for a pivot of that relation: the relation
     * read from the call stack must have the parent and the table of the pivot.
     */
    public function testARelationOfAnotherParentOrTableIsNotTakenForTheRelationOfThePivot(): void
    {
        $this->createPostCommentTable();
        [$post, $other, $tag, $comment] = [$this->post('Hello'), $this->post('Other'), $this->tag('php'), $this->comment()];

        $saved = false;
        Model::getEventDispatcher()?->listen('eloquent.created: '.PostTagPivot::class, static function () use (&$saved, $post, $other, $tag, $comment): void {
            if ($saved) {
                return;
            }

            $saved = true;
            // another parent, same table
            PostTagPivot::fromAttributes($other, ['post_id' => $other->id, 'tag_id' => $tag->id], 'post_tag')
                ->setPivotKeys('post_id', 'tag_id')
                ->setRelatedModel(new Tag())
                ->save()
            ;
            // same parent, another table
            PostCommentPivot::fromAttributes($post, ['post_id' => $post->id, 'comment_id' => $comment->id], 'post_comment')
                ->setPivotKeys('post_id', 'comment_id')
                ->setRelatedModel(new Comment())
                ->save()
            ;
        });

        $post->tags()->attach($tag->id);

        $fields = [];
        foreach ($this->entries(Post::class, TransactionType::ASSOCIATE) as $entry) {
            $fields[$entry->objectId.' '.($entry->getDiffs()['join_table'] ?? '')] = $entry->getDiffSource()['field'] ?? null;
        }

        ksort($fields);
        $expected = [
            $post->id.' post_comment' => null,
            $post->id.' post_tag' => 'tags',
            $other->id.' post_tag' => null,
        ];
        ksort($expected);
        $this->assertSame($expected, $fields);
    }

    private function configureEntities(): void
    {
        $this->configuration()->setEntities([
            Post::class => ['enabled' => true],
            Tag::class => ['enabled' => true],
            Comment::class => ['enabled' => true],
        ]);
    }

    private function setupEntitySchemas(): void
    {
        $schema = Manager::schema();

        $schema->create('posts', static function (Blueprint $table): void {
            $table->increments('id');
            $table->string('title', 255);
            $table->text('body');
            $table->dateTime('created_at')->nullable();
            $table->unsignedInteger('author_id')->nullable();
            $table->softDeletes();
        });

        $schema->create('tags', static function (Blueprint $table): void {
            $table->increments('id');
            $table->string('title', 255);
        });

        $schema->create('comments', static function (Blueprint $table): void {
            $table->increments('id');
            $table->text('body');
            $table->string('author', 255);
            $table->dateTime('created_at')->nullable();
            $table->unsignedInteger('post_id')->nullable();
        });

        $schema->create('post_tag', static function (Blueprint $table): void {
            $table->unsignedInteger('post_id');
            $table->unsignedInteger('tag_id');
            $table->primary(['post_id', 'tag_id']);
        });
    }

    private function createPostCommentTable(): void
    {
        Manager::schema()->create('post_comment', static function (Blueprint $table): void {
            $table->unsignedInteger('post_id');
            $table->unsignedInteger('comment_id');
            $table->primary(['post_id', 'comment_id']);
        });
    }

    private function configuration(): Configuration
    {
        $configuration = $this->provider->getConfiguration();
        $this->assertInstanceOf(Configuration::class, $configuration);

        return $configuration;
    }

    private function post(string $title): Post
    {
        $post = new Post(['title' => $title, 'body' => 'Body']);
        $post->save();

        return $post;
    }

    private function tag(string $title): Tag
    {
        $tag = new Tag(['title' => $title]);
        $tag->save();

        return $tag;
    }

    private function comment(string $body = 'A comment'): Comment
    {
        $comment = new Comment(['body' => $body, 'author' => 'Anakin']);
        $comment->save();

        return $comment;
    }

    /**
     * The associate / dissociate entries of $entity, oldest first.
     *
     * @return list<Entry>
     */
    private function entries(string $entity, ?string $type = null): array
    {
        $entries = [];
        foreach ([TransactionType::ASSOCIATE, TransactionType::DISSOCIATE] as $pivotType) {
            if (null === $type || $type === $pivotType) {
                $entries = [...$entries, ...new Reader($this->provider)->createQuery($entity, ['type' => $pivotType, 'page_size' => null])->execute()];
            }
        }

        usort($entries, static fn (Entry $a, Entry $b): int => $a->id <=> $b->id);

        return $entries;
    }

    /**
     * @param list<string> $queries
     *
     * @return list<string> the queries of $queries that select from $table
     */
    private function selectsFrom(array $queries, string $table): array
    {
        return array_values(array_filter($queries, static fn (string $query): bool => 1 === preg_match('/^select .* from [`"]?'.preg_quote($table, '/').'[`"]?(\s|$)/i', $query)));
    }

    private function lastEntry(string $entity, string $type): Entry
    {
        $entries = $this->entries($entity, $type);
        $this->assertNotEmpty($entries);

        return $entries[array_key_last($entries)];
    }
}
