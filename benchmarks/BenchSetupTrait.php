<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Eloquent\Benchmarks;

use DH\Auditor\Auditor;
use DH\Auditor\Configuration as AuditorConfiguration;
use DH\Auditor\Provider\Eloquent\Configuration;
use DH\Auditor\Provider\Eloquent\EloquentProvider;
use DH\Auditor\Provider\Eloquent\Persistence\Schema\SchemaManager;
use DH\Auditor\Provider\Eloquent\Service\AuditingService;
use DH\Auditor\Provider\Eloquent\Service\StorageService;
use DH\Auditor\Provider\Eloquent\Tests\Fixtures\Model\Author;
use DH\Auditor\Provider\Eloquent\Tests\Fixtures\Model\Post;
use DH\Auditor\Provider\Eloquent\Tests\Fixtures\Model\Tag;
use DH\Auditor\User\User;
use Illuminate\Database\Capsule\Manager;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Events\Dispatcher;
use Symfony\Component\EventDispatcher\EventDispatcher;

/**
 * Capsule, provider and schema of the benchmarks: in-memory SQLite, or the server of BENCH_DATABASE_URL.
 */
trait BenchSetupTrait
{
    private Connection $connection;

    private ?EloquentProvider $provider = null;

    /**
     * @param bool                 $audited false sets up the connection and the models alone, without auditor
     * @param array<string, mixed> $options options of the provider, added to those of the BENCH_* variables
     */
    private function buildProvider(bool $audited = true, array $options = []): void
    {
        $capsule = new Manager();
        $capsule->addConnection($this->connectionConfig());
        $capsule->setAsGlobal();
        $capsule->bootEloquent();

        // the models and the connection share one dispatcher: the pivot events reach the subscriber
        $dispatcher = new Dispatcher();
        Model::setEventDispatcher($dispatcher);
        $this->connection = Manager::connection();
        $this->connection->setEventDispatcher($dispatcher);

        if (!$audited) {
            $this->provider = null;

            return;
        }

        $auditor = new Auditor(new AuditorConfiguration(['timezone' => 'UTC', 'enabled' => true]), new EventDispatcher());

        // BENCH_BATCH_SIZE=0 writes the audit entries one by one, BENCH_BATCH_SIZE=500 by multi-row INSERT statements;
        // without it, the default of the provider ('auto')
        $batchSize = getenv('BENCH_BATCH_SIZE');
        $options += ['table_prefix' => '', 'table_suffix' => '_audit'];
        if (\is_string($batchSize) && '' !== $batchSize) {
            if ('auto' === mb_strtolower($batchSize)) {
                // before 1.2.0 (a base run against an older tag), no 'auto': the default of that version
                if (\defined(Configuration::class.'::BATCH_SIZE_AUTO')) {
                    $options['batch_size'] = 'auto';
                }
            } elseif (ctype_digit($batchSize)) {
                $options['batch_size'] = (int) $batchSize;
            } else {
                throw new \InvalidArgumentException(\sprintf('BENCH_BATCH_SIZE must be "auto" or a number of rows, "%s" given.', $batchSize));
            }
        }

        // BENCH_INTEGRITY=1 chains the audit entries (see docs/providers/eloquent/integrity.md)
        if ('1' === getenv('BENCH_INTEGRITY')) {
            $options['integrity'] = true;
        }

        $this->provider = new EloquentProvider(new Configuration($options));
        $this->provider->registerStorageService(new StorageService('default', $this->connection));
        $this->provider->registerAuditingService(new AuditingService('default', $this->connection));
        $auditor->registerProvider($this->provider);

        $auditor->getConfiguration()->setUserProvider(static fn (): User => new User('1', 'bench.user'));
        $auditor->getConfiguration()->setSecurityProvider(static fn (): array => ['127.0.0.1', 'bench']);

        $this->provider->getConfiguration()->setEntities([
            Author::class => ['enabled' => true],
            Post::class => ['enabled' => true],
            Tag::class => ['enabled' => true],
        ]);
    }

    private function buildSchema(): void
    {
        // a real server keeps the tables of the previous iteration: start from an empty database
        $schema = Manager::schema();
        $schema->dropAllTables();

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

        $schema->create('tags', static function (Blueprint $table): void {
            $table->increments('id');
            $table->string('title', 255);
        });

        $schema->create('post_tag', static function (Blueprint $table): void {
            $table->unsignedInteger('post_id');
            $table->unsignedInteger('tag_id');
            $table->primary(['post_id', 'tag_id']);
        });

        if ($this->provider instanceof EloquentProvider) {
            new SchemaManager($this->provider)->updateAuditSchema();
        }
    }

    /**
     * Connection of BENCH_DATABASE_URL (sqlite:///path, mysql://user:password@host:port/database,
     * pgsql://user:password@host:port/database), in-memory SQLite without it.
     *
     * @return array<string, mixed>
     */
    private function connectionConfig(): array
    {
        $url = getenv('BENCH_DATABASE_URL');
        if (!\is_string($url) || '' === $url) {
            return ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''];
        }

        $parsed = parse_url($url);
        if (false === $parsed) {
            throw new \InvalidArgumentException('BENCH_DATABASE_URL is not a valid URL.');
        }

        $driver = $parsed['scheme'] ?? 'sqlite';
        if ('sqlite' === $driver) {
            $path = $parsed['path'] ?? '/:memory:';

            return ['driver' => 'sqlite', 'database' => '/:memory:' === $path ? ':memory:' : $path, 'prefix' => ''];
        }

        parse_str($parsed['query'] ?? '', $query);

        return [
            'driver' => $driver,
            'host' => $parsed['host'] ?? '127.0.0.1',
            'port' => $parsed['port'] ?? ('pgsql' === $driver ? 5_432 : 3_306),
            'database' => mb_ltrim($parsed['path'] ?? '/auditor', '/'),
            'username' => urldecode($parsed['user'] ?? 'auditor'),
            'password' => urldecode($parsed['pass'] ?? ''),
            'charset' => $query['charset'] ?? ('pgsql' === $driver ? 'utf8' : 'utf8mb4'),
            'prefix' => '',
        ];
    }
}
