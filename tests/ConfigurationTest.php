<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Eloquent\Tests;

use DH\Auditor\Provider\Eloquent\Configuration;
use DH\Auditor\Provider\Eloquent\Tests\Fixtures\Model\Author;
use DH\Auditor\Provider\Eloquent\Tests\Fixtures\Model\Post;
use DH\Auditor\Provider\Eloquent\Tests\Traits\Schema\BlogSchemaSetupTrait;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[Small]
final class ConfigurationTest extends TestCase
{
    use BlogSchemaSetupTrait;

    public function testConfigurationDefaults(): void
    {
        $config = new Configuration([]);
        $this->assertSame('', $config->getTablePrefix());
        $this->assertSame('_audit', $config->getTableSuffix());
        $this->assertSame([], $config->getIgnoredColumns());
        $this->assertTrue($config->isViewerEnabled());
        $this->assertSame(50, $config->getViewerPageSize());
        $this->assertNull($config->getStorageMapper());
    }

    public function testConfigurationCustomOptions(): void
    {
        $config = new Configuration([
            'table_prefix' => 'pre_',
            'table_suffix' => '_log',
            'ignored_columns' => ['password', 'remember_token'],
            'viewer' => false,
        ]);

        $this->assertSame('pre_', $config->getTablePrefix());
        $this->assertSame('_log', $config->getTableSuffix());
        $this->assertSame(['password', 'remember_token'], $config->getIgnoredColumns());
        $this->assertFalse($config->isViewerEnabled());
    }

    public function testComputeAuditTableName(): void
    {
        $config = new Configuration(['table_prefix' => 'pre_', 'table_suffix' => '_log']);
        $this->assertSame('pre_authors_log', $config->computeAuditTableName('authors'));
    }

    public function testSetEntitiesResetsInitialized(): void
    {
        $config = $this->provider->getConfiguration();
        $entities = $config->getEntities();
        $this->assertArrayHasKey(Author::class, $entities);
        $this->assertArrayHasKey('computed_audit_table_name', $entities[Author::class]);
        $this->assertSame('authors_audit', $entities[Author::class]['computed_audit_table_name']);
    }

    public function testEnableDisableAuditFor(): void
    {
        $config = $this->provider->getConfiguration();
        $this->assertTrue($this->provider->isAudited(Post::class));

        $config->disableAuditFor(Post::class);
        $this->assertFalse($this->provider->isAudited(Post::class));

        $config->enableAuditFor(Post::class);
        $this->assertTrue($this->provider->isAudited(Post::class));
    }

    public function testViewerPageSize(): void
    {
        $config = new Configuration(['viewer' => ['page_size' => 25]]);
        $this->assertSame(25, $config->getViewerPageSize());
    }

    public function testStorageMapper(): void
    {
        $config = $this->provider->getConfiguration();
        $mapper = static fn (string $entity, array $services): mixed => $services['default'];
        $config->setStorageMapper($mapper);
        $this->assertSame($mapper, $config->getStorageMapper());
    }
}
