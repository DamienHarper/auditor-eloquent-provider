<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Eloquent\Tests\Persistence\Schema;

use DH\Auditor\Model\TransactionType;
use DH\Auditor\Provider\Eloquent\Persistence\Reader\Reader;
use DH\Auditor\Provider\Eloquent\Persistence\Schema\SchemaManager;
use DH\Auditor\Provider\Eloquent\Service\StorageService;
use DH\Auditor\Provider\Eloquent\Tests\Fixtures\Model\Author;
use DH\Auditor\Provider\Eloquent\Tests\Fixtures\Model\Post;
use DH\Auditor\Provider\Eloquent\Tests\Traits\Schema\BlogSchemaSetupTrait;
use Illuminate\Database\Capsule\Manager;
use Illuminate\Database\Schema\Blueprint;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[Small]
final class SchemaManagerTest extends TestCase
{
    use BlogSchemaSetupTrait;

    public function testAuditTablesExistAfterSetup(): void
    {
        $schema = Manager::schema();
        $this->assertTrue($schema->hasTable('authors_audit'));
        $this->assertTrue($schema->hasTable('posts_audit'));
        $this->assertTrue($schema->hasTable('comments_audit'));
        $this->assertTrue($schema->hasTable('tags_audit'));
    }

    public function testAuditTableHasExpectedColumns(): void
    {
        $schema = Manager::schema();
        $columns = $schema->getColumnListing('authors_audit');

        $expected = ['id', 'schema_version', 'type', 'object_id', 'discriminator', 'transaction_id', 'diffs', 'extra_data', 'blame_id', 'blame', 'created_at'];
        $this->assertEqualsCanonicalizing($expected, $columns);
    }

    public function testUpdateAuditSchemaIsIdempotent(): void
    {
        // Running updateAuditSchema again must not throw
        $schemaManager = new SchemaManager($this->provider);
        $schemaManager->updateAuditSchema();

        $this->assertTrue(Manager::schema()->hasTable('authors_audit'));
    }

    public function testGetAuditTableName(): void
    {
        $schemaManager = new SchemaManager($this->provider);
        $this->assertSame('authors_audit', $schemaManager->getAuditTableName(Author::class));
        $this->assertSame('posts_audit', $schemaManager->getAuditTableName(Post::class));
    }

    public function testNoRootIndexTableWithoutRoots(): void
    {
        $this->assertFalse(Manager::schema()->hasTable('audit_root'));
    }

    public function testLegacyAuditTableIsUpgraded(): void
    {
        $schema = Manager::schema();
        $schema->drop('authors_audit');
        $schema->create('authors_audit', static function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->string('type', 10);
            $table->string('object_id', 255);
            $table->string('discriminator', 255)->nullable();
            $table->string('transaction_hash', 40)->nullable();
            $table->json('diffs')->nullable();
            $table->json('extra_data')->nullable();
            $table->string('blame_id', 255)->nullable();
            $table->string('blame_user', 255)->nullable();
            $table->string('blame_user_fqdn', 255)->nullable();
            $table->string('blame_user_firewall', 100)->nullable();
            $table->string('ip', 45)->nullable();
            $table->dateTime('created_at');
        });
        Manager::table('authors_audit')->insert([
            'type' => 'update',
            'object_id' => '1',
            'transaction_hash' => 'a1b2c3d4e5f6a1b2c3d4e5f6a1b2c3d4e5f6a1b2',
            'diffs' => '{"fullname":{"old":"John","new":"John Doe"}}',
            'blame_id' => '1',
            'blame_user' => 'dark.vador',
            'blame_user_firewall' => 'main',
            'ip' => '1.2.3.4',
            'created_at' => '2020-01-17 22:17:34',
        ]);

        new SchemaManager($this->provider)->updateAuditSchema();

        $columns = $schema->getColumnListing('authors_audit');
        foreach (['schema_version', 'transaction_id', 'blame'] as $column) {
            $this->assertContains($column, $columns);
        }

        // the columns of the legacy table now take what the current format writes
        Manager::table('authors_audit')->insert([
            'type' => str_repeat('x', 11),
            'object_id' => '2',
            'transaction_id' => '01JHZ5V9Q4G6Y6W2M3N4P5Q6R7',
            'diffs' => '{}',
            'created_at' => '2024-01-17 22:17:34.123456',
        ]);
        $row = Manager::table('authors_audit')->where('object_id', '2')->first();
        $this->assertIsObject($row);
        $this->assertSame(str_repeat('x', 11), $row->type);
        $this->assertSame(2, (int) $row->schema_version, 'schema_version defaults to 2 once the legacy rows are marked');
        $this->assertStringStartsWith('2024-01-17 22:17:34.123456', (string) $row->created_at);
        Manager::table('authors_audit')->where('object_id', '2')->delete();

        $author = new Author();
        $author->fullname = 'Han Solo';
        $author->email = 'han.solo@example.com';
        $author->save();

        // idempotent: the entries written since the upgrade are not marked as legacy
        new SchemaManager($this->provider)->updateAuditTable('authors_audit', $this->storageService());

        $reader = new Reader($this->provider);
        [$legacy] = $reader->createQuery(Author::class, ['type' => TransactionType::UPDATE, 'page_size' => null])->execute();
        $this->assertSame(1, $legacy->schemaVersion);
        $this->assertSame('a1b2c3d4e5f6a1b2c3d4e5f6a1b2c3d4e5f6a1b2', $legacy->transactionId);
        $this->assertSame('dark.vador', $legacy->username);
        $this->assertSame('1.2.3.4', $legacy->ip);
        // native JSON columns (MySQL) do not keep the order of the keys
        $diffs = $legacy->getDiffs();
        $this->assertIsArray($diffs['fullname'] ?? null);
        ksort($diffs['fullname']);
        $this->assertSame(['fullname' => ['new' => 'John Doe', 'old' => 'John']], $diffs);

        [$current] = $reader->createQuery(Author::class, ['object_id' => (string) $author->getKey(), 'page_size' => null])->execute();
        $this->assertSame(2, $current->schemaVersion);
        $this->assertSame('Han Solo', $current->getDiffs()['fullname']['new']);

        // the legacy entries of a transaction are found by their transaction_hash
        $byTransaction = $reader->getAuditsByTransactionId('a1b2c3d4e5f6a1b2c3d4e5f6a1b2c3d4e5f6a1b2');
        $this->assertSame([Author::class], array_keys($byTransaction));
        $this->assertCount(1, $byTransaction[Author::class]);
    }

    private function storageService(): StorageService
    {
        $storageService = $this->provider->getStorageServiceForEntity(Author::class);
        $this->assertInstanceOf(StorageService::class, $storageService);

        return $storageService;
    }
}
