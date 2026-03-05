<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Eloquent\Tests\Traits\Schema;

use DH\Auditor\Provider\Eloquent\Tests\Fixtures\Model\Author;
use DH\Auditor\Provider\Eloquent\Tests\Fixtures\Model\Comment;
use DH\Auditor\Provider\Eloquent\Tests\Fixtures\Model\Post;
use DH\Auditor\Provider\Eloquent\Tests\Fixtures\Model\Tag;
use Illuminate\Database\Capsule\Manager;
use Illuminate\Database\Schema\Blueprint;

trait BlogSchemaSetupTrait
{
    use SchemaSetupTrait;

    private function configureEntities(): void
    {
        $this->provider->getConfiguration()->setEntities([
            Author::class => [
                'enabled' => true,
                'roles' => [
                    'view' => ['ROLE1', 'ROLE2'],
                ],
            ],
            Post::class => ['enabled' => true],
            Comment::class => ['enabled' => true],
            Tag::class => ['enabled' => true],
        ]);
    }

    private function setupEntitySchemas(): void
    {
        $schema = Manager::schema();

        $schema->create('authors', static function (Blueprint $table): void {
            $table->increments('id');
            $table->string('fullname', 255);
            $table->string('email', 255);
        });

        $schema->create('posts', static function (Blueprint $table): void {
            $table->increments('id');
            $table->string('title', 255);
            $table->text('body');
            $table->dateTime('created_at')->nullable();
            $table->unsignedInteger('author_id')->nullable();
            $table->softDeletes();
        });

        $schema->create('comments', static function (Blueprint $table): void {
            $table->increments('id');
            $table->text('body');
            $table->string('author', 255);
            $table->dateTime('created_at')->nullable();
            $table->unsignedInteger('post_id')->nullable();
        });

        $schema->create('tags', static function (Blueprint $table): void {
            $table->increments('id');
            $table->string('title', 255);
        });

        $schema->create('post_tag', static function (Blueprint $table): void {
            $table->unsignedInteger('post_id');
            $table->unsignedInteger('tag_id');
            $table->primary(['post_id', 'tag_id']);
        });
    }

    private function setupEntities(): void
    {
        $connection = $this->getDefaultConnection();

        // ------------------------------------------------------------------
        // TRANSACTION #1 — insert base data
        // ------------------------------------------------------------------
        $connection->transaction(static function (): void {
            $author1 = new Author();
            $author1->fullname = 'John';
            $author1->email = 'john.doe@gmail.com';
            $author1->save();

            $author2 = new Author();
            $author2->fullname = 'Chuck Norris';
            $author2->email = 'chuck.norris@gmail.com';
            $author2->save();

            $author3 = new Author();
            $author3->fullname = 'Luke Skywalker';
            $author3->email = 'luke.skywalker@gmail.com';
            $author3->save();

            $post1 = new Post();
            $post1->title = 'First post';
            $post1->body = 'Here is the body';
            $post1->created_at = new \DateTimeImmutable('2020-01-17 22:17:34');
            $post1->save();

            $post2 = new Post();
            $post2->title = 'Second post';
            $post2->body = 'Here is another body';
            $post2->created_at = new \DateTimeImmutable('2020-01-17 22:17:34');
            $post2->save();

            $post3 = new Post();
            $post3->title = 'Third post';
            $post3->body = 'Here is another body';
            $post3->created_at = new \DateTimeImmutable('2020-01-17 22:17:34');
            $post3->save();

            $post4 = new Post();
            $post4->title = 'Fourth post';
            $post4->body = 'Here is the body';
            $post4->created_at = new \DateTimeImmutable('2020-01-17 22:17:34');
            $post4->save();

            $comment1 = new Comment();
            $comment1->body = 'First comment about post #1';
            $comment1->author = 'Dark Vador';
            $comment1->created_at = new \DateTimeImmutable('2020-01-17 22:17:34');
            $comment1->save();

            $comment2 = new Comment();
            $comment2->body = 'First comment about post #3';
            $comment2->author = 'Yoshi';
            $comment2->created_at = new \DateTimeImmutable('2020-01-17 22:17:34');
            $comment2->save();

            $comment3 = new Comment();
            $comment3->body = 'Second comment about post #3';
            $comment3->author = 'Mario';
            $comment3->created_at = new \DateTimeImmutable('2020-01-17 22:17:34');
            $comment3->save();

            $tag1 = new Tag();
            $tag1->title = 'techno';
            $tag1->save();

            $tag2 = new Tag();
            $tag2->title = 'house';
            $tag2->save();

            $tag3 = new Tag();
            $tag3->title = 'hardcore';
            $tag3->save();

            $tag4 = new Tag();
            $tag4->title = 'jungle';
            $tag4->save();

            $tag5 = new Tag();
            $tag5->title = 'gabber';
            $tag5->save();
        });

        // Reload fresh instances from DB after transaction #1
        $author1 = Author::find(1);
        $author3 = Author::find(3);
        $post1 = Post::find(1);
        $post2 = Post::find(2);
        $post3 = Post::find(3);
        $post4 = Post::find(4);
        $comment1 = Comment::find(1);
        $comment2 = Comment::find(2);
        $comment3 = Comment::find(3);
        $tag1 = Tag::find(1);
        $tag2 = Tag::find(2);
        $tag3 = Tag::find(3);
        $tag4 = Tag::find(4);
        $tag5 = Tag::find(5);

        // ------------------------------------------------------------------
        // TRANSACTION #2 — update author name
        // ------------------------------------------------------------------
        $connection->transaction(static function () use ($author1): void {
            $author1->fullname = 'John Doe';
            $author1->save();
        });

        // ------------------------------------------------------------------
        // TRANSACTION #3 — assign authors to posts and comments to posts
        // ------------------------------------------------------------------
        $connection->transaction(static function () use ($author1, $author3, $post1, $post2, $post3, $post4, $comment1, $comment2, $comment3): void {
            $post1->author_id = $author1->id;
            $post1->save();

            $post2->author_id = $author1->id;
            $post2->save();

            $post3->author_id = Author::find(2)->id;
            $post3->save();

            $post4->author_id = $author3->id;
            $post4->save();

            $comment1->post_id = $post1->id;
            $comment1->save();

            $comment2->post_id = $post3->id;
            $comment2->save();

            $comment3->post_id = $post3->id;
            $comment3->save();
        });

        // ------------------------------------------------------------------
        // TRANSACTION #4 — attach post↔tag M2M (requires PostTagPivot)
        // ------------------------------------------------------------------
        $connection->transaction(static function () use ($post1, $post3, $post4, $tag1, $tag2, $tag3, $tag4, $tag5): void {
            $post1->tags()->attach([$tag1->id, $tag2->id]);
            $post3->tags()->attach([$tag1->id, $tag3->id, $tag5->id]);
            $post4->tags()->attach([$tag2->id, $tag4->id, $tag5->id]);
        });

        // ------------------------------------------------------------------
        // TRANSACTION #5 — detach pivot + soft-delete author
        // ------------------------------------------------------------------
        $connection->transaction(static function () use ($post4, $tag4, $tag5, $author3): void {
            $post4->tags()->detach([$tag4->id, $tag5->id]);

            $author3->delete(); // hard delete (Author has no SoftDeletes)
        });
    }
}
