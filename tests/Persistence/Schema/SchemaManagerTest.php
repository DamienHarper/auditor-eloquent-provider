<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Eloquent\Tests\Persistence\Schema;

use DH\Auditor\Provider\Eloquent\Persistence\Schema\SchemaManager;
use DH\Auditor\Provider\Eloquent\Tests\Fixtures\Model\Author;
use DH\Auditor\Provider\Eloquent\Tests\Fixtures\Model\Post;
use DH\Auditor\Provider\Eloquent\Tests\Traits\Schema\BlogSchemaSetupTrait;
use Illuminate\Database\Capsule\Manager;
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

        $expected = ['id', 'type', 'object_id', 'discriminator', 'transaction_hash', 'diffs', 'extra_data', 'blame_id', 'blame_user', 'blame_user_fqdn', 'blame_user_firewall', 'ip', 'created_at'];
        foreach ($expected as $column) {
            $this->assertContains($column, $columns, 'Missing column: '.$column);
        }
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
}
