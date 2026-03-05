<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Eloquent\Tests\Auditing\Attribute;

use DH\Auditor\Provider\Eloquent\Auditing\Attribute\AttributeLoader;
use DH\Auditor\Provider\Eloquent\Tests\Fixtures\Model\AuditableModel;
use DH\Auditor\Provider\Eloquent\Tests\Fixtures\Model\Author;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[Small]
final class AttributeLoaderTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        AttributeLoader::clearCache();
    }

    public function testLoadReturnsEmptyForClassWithoutAuditableAttribute(): void
    {
        $result = new AttributeLoader()->load([Author::class]);
        $this->assertSame([], $result);
    }

    public function testLoadPreservesExistingEntities(): void
    {
        $existing = [Author::class => ['enabled' => true]];
        $result = new AttributeLoader()->load([Author::class], $existing);
        $this->assertArrayHasKey(Author::class, $result);
        $this->assertTrue($result[Author::class]['enabled']);
    }

    public function testLoadWithAuditableAttribute(): void
    {
        $result = new AttributeLoader()->load([AuditableModel::class]);
        $this->assertArrayHasKey(AuditableModel::class, $result);
        $this->assertTrue($result[AuditableModel::class]['enabled']);
    }

    public function testLoadWithIgnoreAttribute(): void
    {
        $result = new AttributeLoader()->load([AuditableModel::class]);
        $this->assertArrayHasKey(AuditableModel::class, $result);
        $this->assertContains('secret', $result[AuditableModel::class]['ignored_columns']);
    }

    public function testLoadWithSecurityAttribute(): void
    {
        $result = new AttributeLoader()->load([AuditableModel::class]);
        $this->assertArrayHasKey(AuditableModel::class, $result);
        $this->assertSame(['ROLE_ADMIN'], $result[AuditableModel::class]['roles']['view']);
    }

    public function testLoadSkipsNonExistentClass(): void
    {
        $result = new AttributeLoader()->load(['NonExistentClass']);
        $this->assertSame([], $result);
    }

    public function testLoadDoesNotOverrideExplicitConfig(): void
    {
        // Existing explicit config takes precedence over attribute-loaded config
        $existing = [AuditableModel::class => ['enabled' => false]];
        $result = new AttributeLoader()->load([AuditableModel::class], $existing);
        // Attribute-loaded config should NOT override explicit config
        $this->assertFalse($result[AuditableModel::class]['enabled']);
    }

    public function testCachePreventsDuplicateReflection(): void
    {
        $loader = new AttributeLoader();
        $result1 = $loader->load([Author::class]);
        $result2 = $loader->load([Author::class]);
        // Both calls should return the same (empty) result for Author
        $this->assertSame($result1, $result2);
    }
}
