<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Eloquent\Benchmarks;

use DH\Auditor\Provider\Eloquent\Tests\Fixtures\Model\Author;
use DH\Auditor\Provider\Eloquent\Tests\Fixtures\Model\Post;
use DH\Auditor\Provider\Eloquent\Tests\Fixtures\Model\Tag;
use PhpBench\Attributes as Bench;

/**
 * Benchmarks the auditing of model events (EloquentSubscriber, TransactionProcessor, persist()).
 *
 * Run:
 *   composer bench
 *
 * Store a baseline, then compare against it:
 *   composer bench:baseline
 *   composer bench:compare
 *
 * Environment: BENCH_N (models per subject, default 50), BENCH_BATCH_SIZE (0, a size, or auto: the default of the
 * provider) and BENCH_DATABASE_URL (a server, e.g. "pgsql://postgres:postgres@127.0.0.1:5432/auditor"; in-memory SQLite
 * without it).
 *
 * Each iteration starts with a warm-up (not measured) that loads the classes of the pipeline. The *WithoutAuditor
 * subjects run the same writes without auditor: the difference with their audited subject is the cost of auditing.
 */
#[Bench\Iterations(5)]
#[Bench\Revs(1)]
class AuditBench
{
    use BenchSetupTrait;

    private int $n;

    /** @var list<Post> */
    private array $posts = [];

    /** @var list<Tag> */
    private array $tags = [];

    /** @var list<Author> */
    private array $authors = [];

    public function setUp(): void
    {
        $this->setUpBase();
    }

    public function setUpWithoutAuditor(): void
    {
        $this->setUpBase(false);
    }

    public function setUpSeeded(): void
    {
        $this->setUpBase();
        $this->seed();
    }

    public function setUpSeededWithoutAuditor(): void
    {
        $this->setUpBase(false);
        $this->seed();
    }

    // -------------------------------------------------------------------------
    //  benchInsert — N creates in one database transaction
    // -------------------------------------------------------------------------

    #[Bench\BeforeMethods(['setUp'])]
    #[Bench\AfterMethods(['tearDownBase'])]
    public function benchInsert(): void
    {
        $this->connection->transaction(fn () => $this->createAuthors());
    }

    #[Bench\BeforeMethods(['setUpWithoutAuditor'])]
    #[Bench\AfterMethods(['tearDownBase'])]
    public function benchInsertWithoutAuditor(): void
    {
        $this->connection->transaction(fn () => $this->createAuthors());
    }

    // -------------------------------------------------------------------------
    //  benchInsertAutoCommit — N creates outside of any transaction: the cost per change, where a statement prepared
    //  again for every change shows
    // -------------------------------------------------------------------------

    #[Bench\BeforeMethods(['setUp'])]
    #[Bench\AfterMethods(['tearDownBase'])]
    public function benchInsertAutoCommit(): void
    {
        $this->createAuthors();
    }

    #[Bench\BeforeMethods(['setUpWithoutAuditor'])]
    #[Bench\AfterMethods(['tearDownBase'])]
    public function benchInsertAutoCommitWithoutAuditor(): void
    {
        $this->createAuthors();
    }

    // -------------------------------------------------------------------------
    //  benchUpdate — N updates (title, body) in one database transaction
    // -------------------------------------------------------------------------

    #[Bench\BeforeMethods(['setUpSeeded'])]
    #[Bench\AfterMethods(['tearDownBase'])]
    public function benchUpdate(): void
    {
        $this->connection->transaction(fn () => $this->updatePosts());
    }

    #[Bench\BeforeMethods(['setUpSeededWithoutAuditor'])]
    #[Bench\AfterMethods(['tearDownBase'])]
    public function benchUpdateWithoutAuditor(): void
    {
        $this->connection->transaction(fn () => $this->updatePosts());
    }

    // -------------------------------------------------------------------------
    //  benchRemove — N deletes (authors) in one database transaction
    // -------------------------------------------------------------------------

    #[Bench\BeforeMethods(['setUpSeeded'])]
    #[Bench\AfterMethods(['tearDownBase'])]
    public function benchRemove(): void
    {
        $this->connection->transaction(fn () => $this->removeAuthors());
    }

    #[Bench\BeforeMethods(['setUpSeededWithoutAuditor'])]
    #[Bench\AfterMethods(['tearDownBase'])]
    public function benchRemoveWithoutAuditor(): void
    {
        $this->connection->transaction(fn () => $this->removeAuthors());
    }

    // -------------------------------------------------------------------------
    //  benchAttach — N pivot rows (post → tag) attached in one database transaction
    // -------------------------------------------------------------------------

    #[Bench\BeforeMethods(['setUpSeeded'])]
    #[Bench\AfterMethods(['tearDownBase'])]
    public function benchAttach(): void
    {
        $this->connection->transaction(fn () => $this->attachTags());
    }

    #[Bench\BeforeMethods(['setUpSeededWithoutAuditor'])]
    #[Bench\AfterMethods(['tearDownBase'])]
    public function benchAttachWithoutAuditor(): void
    {
        $this->connection->transaction(fn () => $this->attachTags());
    }

    public function tearDownBase(): void
    {
        $this->provider?->reset();
        $this->connection->disconnect();
        $this->posts = [];
        $this->tags = [];
        $this->authors = [];
    }

    // -------------------------------------------------------------------------
    //  Measured writes, shared by the audited subjects and the subjects without auditor
    // -------------------------------------------------------------------------

    private function createAuthors(): void
    {
        for ($i = 0; $i < $this->n; ++$i) {
            $author = new Author();
            $author->fullname = "Author {$i}";
            $author->email = "author{$i}@bench.test";
            $author->save();
        }
    }

    private function updatePosts(): void
    {
        foreach ($this->posts as $i => $post) {
            $post->title = "Updated Post {$i}";
            $post->body = "Updated body content for post number {$i}";
            $post->save();
        }
    }

    private function removeAuthors(): void
    {
        foreach ($this->authors as $author) {
            $author->delete();
        }
    }

    private function attachTags(): void
    {
        $tagCount = \count($this->tags);
        foreach ($this->posts as $i => $post) {
            $post->tags()->attach($this->tags[$i % $tagCount]->id);
        }
    }

    // -------------------------------------------------------------------------
    //  Setup helpers (not measured)
    // -------------------------------------------------------------------------

    private function setUpBase(bool $audited = true): void
    {
        $this->n = max(1, (int) (getenv('BENCH_N') ?: 50));
        $this->posts = [];
        $this->tags = [];
        $this->authors = [];

        $this->buildProvider($audited);
        $this->buildSchema();
        $this->warmUp();
    }

    /**
     * Creates, updates, attaches, detaches and deletes a few models: the classes of the pipeline are loaded before the
     * measured writes.
     */
    private function warmUp(): void
    {
        $this->connection->transaction(static function (): void {
            $author = new Author();
            $author->fullname = 'Warm-up';
            $author->email = 'warm-up@bench.test';
            $author->save();

            $tag = new Tag();
            $tag->title = 'Warm-up';
            $tag->save();

            $post = new Post();
            $post->title = 'Warm-up';
            $post->body = 'Warm-up';
            $post->save();

            $post->title = 'Warmed up';
            $post->save();
            $post->tags()->attach($tag->id);
            $post->tags()->detach($tag->id);

            $post->forceDelete();
            $tag->delete();
            $author->delete();
        });

        // and outside of a transaction
        $author = new Author();
        $author->fullname = 'Warm-up';
        $author->email = 'warm-up@bench.test';
        $author->save();
        $author->delete();
    }

    private function seed(): void
    {
        $tagCount = max(1, intdiv($this->n, 5));
        $this->connection->transaction(function () use ($tagCount): void {
            for ($i = 0; $i < $tagCount; ++$i) {
                $tag = new Tag();
                $tag->title = "Tag {$i}";
                $tag->save();
                $this->tags[] = $tag;
            }

            for ($i = 0; $i < $this->n; ++$i) {
                $post = new Post();
                $post->title = "Post {$i}";
                $post->body = "Initial body for post {$i}";
                $post->save();
                $this->posts[] = $post;

                $author = new Author();
                $author->fullname = "Author {$i}";
                $author->email = "author{$i}@bench.test";
                $author->save();
                $this->authors[] = $author;
            }
        });
    }
}
