<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Eloquent\Benchmarks;

use DH\Auditor\Provider\Eloquent\Tests\Fixtures\Model\Post;
use Illuminate\Database\Capsule\Manager;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use PhpBench\Attributes as Bench;

/**
 * Benchmarks the `direct_queries` option: UPDATE, DELETE and INSERT statements run without model event on BENCH_N posts
 * (default 500), and the save of BENCH_N posts, with each mode of the option. The posts are inserted before each
 * iteration, outside the measured time.
 *
 *   BENCH_N=500 vendor/bin/phpbench run benchmarks/DirectQueryBench.php --report=aggregate
 *   BENCH_DATABASE_URL="mysql://…" BENCH_N=500 vendor/bin/phpbench run benchmarks/DirectQueryBench.php --report=aggregate
 *
 * Not part of the comparison of bench.yml: the base branch of the pull request that added it has no such option.
 */
#[Bench\Iterations(5)]
#[Bench\Revs(1)]
#[Bench\BeforeMethods(['setUpPosts'])]
#[Bench\AfterMethods(['tearDownPosts'])]
#[Bench\ParamProviders(['provideModes'])]
class DirectQueryBench
{
    use BenchSetupTrait;

    private int $n;

    /** @var Collection<int, Post> */
    private Collection $posts;

    /**
     * @return iterable<string, array{mode: string}>
     */
    public function provideModes(): iterable
    {
        yield 'ignore' => ['mode' => 'ignore'];

        yield 'warn' => ['mode' => 'warn'];

        yield 'audit' => ['mode' => 'audit'];
    }

    /**
     * @param array{mode: string} $params
     */
    public function setUpPosts(array $params): void
    {
        $this->n = max(10, (int) (getenv('BENCH_N') ?: 500));
        $this->buildProvider(true, ['direct_queries' => $params['mode'], 'direct_queries_max_rows' => $this->n]);
        $this->buildSchema();

        $this->provider->getConfiguration()->disableAuditFor(Post::class);
        foreach (array_chunk($this->rows(), 100) as $chunk) {
            Manager::table('posts')->insert($chunk);
        }

        $this->provider->getConfiguration()->enableAuditFor(Post::class);

        $this->posts = Post::query()->orderBy('id')->get();

        // warm-up, not measured: loads the classes of the pipeline
        Manager::table('posts')->where('id', $this->posts->last()?->getKey())->update(['title' => 'warm-up']);
    }

    public function tearDownPosts(): void
    {
        $this->connection->disconnect();
    }

    /**
     * One UPDATE changing the N posts.
     */
    public function benchQueryUpdate(): void
    {
        Post::query()->update(['body' => 'Changed by a query']);
    }

    /**
     * One DELETE removing the N posts.
     */
    public function benchQueryDelete(): void
    {
        Post::query()->forceDelete();
    }

    /**
     * N single-row UPDATE statements in one transaction: the cost per statement.
     */
    public function benchSingleRowUpdates(): void
    {
        $this->connection->transaction(function (): void {
            foreach ($this->posts as $post) {
                Manager::table('posts')->where('id', $post->getKey())->update(['body' => 'Changed']);
            }
        });
    }

    /**
     * The N posts changed and saved in one transaction: the cost of watching the statements of the models, which are
     * not audited twice.
     */
    public function benchModelUpdates(): void
    {
        $this->connection->transaction(function (): void {
            $this->posts->each(static fn (Model $post): bool => $post->setAttribute('body', 'Changed by a model')->save());
        });
    }

    /**
     * One INSERT adding N posts.
     */
    public function benchQueryInsert(): void
    {
        Post::query()->insert($this->rows());
    }

    /**
     * N single-row INSERT statements in one transaction: the cost per statement.
     */
    public function benchSingleRowInserts(): void
    {
        $this->connection->transaction(function (): void {
            foreach ($this->rows() as $row) {
                Manager::table('posts')->insertGetId($row);
            }
        });
    }

    /**
     * N new posts saved in one transaction: the cost of watching the statements of the models.
     */
    public function benchModelInserts(): void
    {
        $this->connection->transaction(function (): void {
            foreach ($this->rows() as $row) {
                new Post()->forceFill($row)->save();
            }
        });
    }

    /**
     * @return list<array<string, string>>
     */
    private function rows(): array
    {
        $rows = [];
        for ($i = 0; $i < $this->n; ++$i) {
            $rows[] = ['title' => "Post {$i}", 'body' => "Body of post {$i}", 'created_at' => '2020-01-01 00:00:00'];
        }

        return $rows;
    }
}
