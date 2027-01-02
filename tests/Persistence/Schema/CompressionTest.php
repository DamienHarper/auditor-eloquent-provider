<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Eloquent\Tests\Persistence\Schema;

use DH\Auditor\Provider\Eloquent\Configuration;
use DH\Auditor\Provider\Eloquent\Persistence\Reader\Reader;
use DH\Auditor\Provider\Eloquent\Persistence\Schema\SchemaManager;
use DH\Auditor\Provider\Eloquent\Tests\Fixtures\Model\Post;
use DH\Auditor\Provider\Eloquent\Tests\Traits\Schema\BlogSchemaSetupTrait;
use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager;
use Illuminate\Database\Connectors\ConnectionFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\MySqlConnection;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Events\Dispatcher;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;

/**
 * The "compression" option: diffs and extra_data stored compressed on MariaDB.
 *
 * @internal
 */
#[Small]
final class CompressionTest extends TestCase
{
    use BlogSchemaSetupTrait;

    public function testTheOptionIsOffByDefault(): void
    {
        $this->assertFalse(new Configuration([])->isCompressionEnabled());
        $this->assertTrue(new Configuration(['compression' => true])->isCompressionEnabled());
    }

    public function testNewAuditTablesAreCompressed(): void
    {
        $this->requiresMariaDb();

        $this->assertSame(['diffs', 'extra_data'], $this->compressedColumns('posts_audit'));
        $this->assertSame(['diffs', 'extra_data'], $this->compressedColumns('comments_audit'));
    }

    public function testCompressedEntriesAreReadAsUsual(): void
    {
        $post = Post::findOrFail(1);
        $post->body = str_repeat('A long body. ', 50);
        $post->save();

        $entries = new Reader($this->provider)->createQuery(Post::class, ['object_id' => 1, 'type' => 'update'])->execute();
        $this->assertSame(str_repeat('A long body. ', 50), $entries[0]->getDiffs()['body']['new']);
    }

    public function testDisablingTheOptionDecompressesExistingTables(): void
    {
        $this->requiresMariaDb();
        $before = $this->diffsOf('posts_audit');

        $this->replaceProvider(false);
        new SchemaManager($this->provider)->updateAuditSchema();

        $this->assertSame([], $this->compressedColumns('posts_audit'));
        $this->assertSame($before, $this->diffsOf('posts_audit'));

        // and enabling it again compresses them
        $this->replaceProvider(true);
        new SchemaManager($this->provider)->updateAuditSchema();

        $this->assertSame(['diffs', 'extra_data'], $this->compressedColumns('posts_audit'));
        $this->assertSame($before, $this->diffsOf('posts_audit'));
    }

    public function testAnUpgradedTableIsCompressed(): void
    {
        $this->requiresMariaDb();
        Manager::schema()->table('posts_audit', static function (Blueprint $table): void {
            $table->dropColumn('extra_data');
        });

        new SchemaManager($this->provider)->updateAuditSchema();

        // the added column is compressed too
        $this->assertSame(['diffs', 'extra_data'], $this->compressedColumns('posts_audit'));
    }

    public function testTheTablePrefixOfTheConnectionIsHonoured(): void
    {
        $this->requiresMariaDb();
        // a connection of the same database whose tables are prefixed
        $connection = new ConnectionFactory(new Container())->make([...$this->getDefaultConnection()->getConfig(), 'prefix' => 'app_'], 'prefixed');
        $provider = $this->createEloquentProvider($this->createProviderConfiguration(['compression' => true]), $connection);
        $provider->getConfiguration()->setEntities([Post::class => ['enabled' => true]]);

        try {
            new SchemaManager($provider)->updateAuditSchema();
        } finally {
            $provider->reset();
            $connection->disconnect();
        }

        $this->assertSame(['diffs', 'extra_data'], $this->compressedColumns('app_posts_audit'));
    }

    public function testTheOptionChangesNothingOnOtherPlatforms(): void
    {
        $connection = $this->getDefaultConnection();
        if ($connection instanceof MySqlConnection && $connection->isMaria()) {
            $this->markTestSkipped('Other platforms than MariaDB.');
        }

        $columns = Manager::schema()->getColumns('posts_audit');
        new SchemaManager($this->provider)->updateAuditSchema();

        $this->assertSame($columns, Manager::schema()->getColumns('posts_audit'));
    }

    private function requiresMariaDb(): void
    {
        $connection = $this->getDefaultConnection();
        if (!$connection instanceof MySqlConnection || !$connection->isMaria()) {
            $this->markTestSkipped('Column compression is a MariaDB feature.');
        }
    }

    /**
     * @return list<string>
     */
    private function compressedColumns(string $table): array
    {
        $columns = \array_map(
            static fn (object $row): string => mb_strtolower((string) ((array) $row)['name']),
            $this->getDefaultConnection()->select(
                "SELECT COLUMN_NAME AS name FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_TYPE LIKE '%COMPRESSED%'",
                [$table],
            )
        );
        sort($columns);

        return $columns;
    }

    /**
     * @return list<string>
     */
    private function diffsOf(string $table): array
    {
        return \array_map(\strval(...), Manager::table($table)->orderBy('id')->pluck('diffs')->all());
    }

    private function replaceProvider(bool $compression): void
    {
        $dispatcher = new Dispatcher();
        Model::setEventDispatcher($dispatcher);
        Manager::connection()->setEventDispatcher($dispatcher);
        $this->provider = $this->createEloquentProvider($this->createProviderConfiguration(['compression' => $compression]));
        $this->configureEntities();
    }

    private function createAndInitEloquentProvider(): void
    {
        $this->provider = $this->createEloquentProvider($this->createProviderConfiguration(['compression' => true]));
    }
}
