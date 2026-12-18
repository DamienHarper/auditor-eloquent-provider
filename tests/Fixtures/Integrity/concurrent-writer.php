<?php

declare(strict_types=1);

/*
 * Writes audited models to the database of DATABASE_URL (a server, or an SQLite file), with the integrity option on, for ConcurrentWritesTest:
 * several of these processes run at once on the same chained audit tables.
 *
 * Usage: php concurrent-writer.php <iterations> <batch size> <seed>
 */

use DH\Auditor\Auditor;
use DH\Auditor\Configuration as AuditorConfiguration;
use DH\Auditor\Provider\Eloquent\Configuration;
use DH\Auditor\Provider\Eloquent\EloquentProvider;
use DH\Auditor\Provider\Eloquent\Service\AuditingService;
use DH\Auditor\Provider\Eloquent\Service\StorageService;
use DH\Auditor\Provider\Eloquent\Tests\Fixtures\Model\Author;
use DH\Auditor\Provider\Eloquent\Tests\Fixtures\Model\Post;
use DH\Auditor\User\User;
use Illuminate\Database\Capsule\Manager;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\MySqlConnection;
use Illuminate\Database\SQLiteConnection;
use Illuminate\Events\Dispatcher;
use Symfony\Component\EventDispatcher\EventDispatcher;

require __DIR__.'/../../../vendor/autoload.php';

[, $iterations, $batchSize, $seed] = $argv + [null, '20', '0', '1'];
mt_srand((int) $seed);

$url = getenv('DATABASE_URL');
if (!is_string($url) || '' === $url) {
    fwrite(STDERR, "DATABASE_URL is required.\n");

    exit(1);
}

$parsed = parse_url($url);
$driver = $parsed['scheme'] ?? 'mysql';
$capsule = new Manager();
$capsule->addConnection('sqlite' === $driver ? ['driver' => 'sqlite', 'database' => mb_ltrim($parsed['path'] ?? '', '/'), 'prefix' => ''] : [
    'driver' => $driver,
    'host' => $parsed['host'] ?? '127.0.0.1',
    'port' => $parsed['port'] ?? ('pgsql' === $driver ? 5_432 : 3_306),
    'database' => mb_ltrim($parsed['path'] ?? '/auditor', '/'),
    'username' => $parsed['user'] ?? 'auditor',
    'password' => $parsed['pass'] ?? '',
    'charset' => 'pgsql' === $driver ? 'utf8' : 'utf8mb4',
    'prefix' => '',
]);
$capsule->setAsGlobal();
$capsule->bootEloquent();
$dispatcher = new Dispatcher();
Model::setEventDispatcher($dispatcher);
$connection = Manager::connection();
$connection->setEventDispatcher($dispatcher);
if ($connection instanceof MySqlConnection && $connection->isMaria()) {
    // MariaDB 11.6+ (innodb_snapshot_isolation) refuses, in REPEATABLE READ, a locking read of a row changed since the
    // snapshot of the transaction: chained tables need READ COMMITTED there, as on PostgreSQL
    $connection->statement('SET SESSION TRANSACTION ISOLATION LEVEL READ COMMITTED');
}

$auditor = new Auditor(new AuditorConfiguration(['timezone' => 'UTC', 'enabled' => true]), new EventDispatcher());
$provider = new EloquentProvider(new Configuration(['integrity' => true, 'batch_size' => is_numeric($batchSize) ? (int) $batchSize : $batchSize]));
$auditor->registerProvider($provider);
$provider->registerStorageService(new StorageService('default', $connection));
$provider->registerAuditingService(new AuditingService('default', $connection));
$provider->getConfiguration()->setEntities([Author::class => ['enabled' => true], Post::class => ['enabled' => true]]);
$auditor->getConfiguration()->setUserProvider(static fn (): User => new User($seed, 'writer'.$seed));

for ($i = 0; $i < (int) $iterations; ++$i) {
    $author = new Author();
    $author->fullname = 'Writer '.$seed.' #'.$i;
    $author->email = 'writer'.$seed.'@example.com';
    $post = new Post();
    $post->title = 'Post '.$seed.' #'.$i;
    $post->body = 'Body';

    // the tables are written in either order, each change on its own (auto-commit) or in one transaction
    $models = 0 === mt_rand(0, 1) ? [$author, $post] : [$post, $author];
    if (0 === mt_rand(0, 1)) {
        foreach ($models as $model) {
            $model->save();
        }
    } else {
        $connection->transaction(static function () use ($connection, $models): void {
            // a read first, as most transactions do: on MariaDB, it opens the snapshot the locking reads are checked against
            // (not on SQLite, where a transaction that reads before it writes fails when another one writes meanwhile)
            if (!$connection instanceof SQLiteConnection) {
                $connection->select('SELECT COUNT(*) FROM authors');
            }
            foreach ($models as $model) {
                $model->save();
            }
        });
    }
}
