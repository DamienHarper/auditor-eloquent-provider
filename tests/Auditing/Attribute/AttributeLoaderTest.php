<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Eloquent\Tests\Auditing\Attribute;

use DH\Auditor\Exception\InvalidArgumentException;
use DH\Auditor\Provider\Eloquent\Auditing\Attribute\AttributeLoader;
use DH\Auditor\Provider\Eloquent\Tests\Fixtures\Model\Account;
use DH\Auditor\Provider\Eloquent\Tests\Fixtures\Model\AuditableModel;
use DH\Auditor\Provider\Eloquent\Tests\Fixtures\Model\Author;
use DH\Auditor\Provider\Eloquent\Tests\Fixtures\Model\ClassDiffLabelWithoutField;
use DH\Auditor\Provider\Eloquent\Tests\Fixtures\Model\ClassIgnoreWithoutField;
use DH\Auditor\Provider\Eloquent\Tests\Fixtures\Model\ClassMaskWithoutField;
use DH\Auditor\Provider\Eloquent\Tests\Fixtures\Model\ClassRelabelledProduct;
use DH\Auditor\Provider\Eloquent\Tests\Fixtures\Model\Product;
use DH\Auditor\Provider\Eloquent\Tests\Fixtures\Model\PropertyDiffLabelWithField;
use DH\Auditor\Provider\Eloquent\Tests\Fixtures\Model\RelabelledProduct;
use DH\Auditor\Provider\Eloquent\Tests\Fixtures\Model\RootedComment;
use DH\Auditor\Provider\Eloquent\Tests\Fixtures\Model\UnmarkedAccount;
use DH\Auditor\Provider\Eloquent\Tests\Fixtures\Resolver\CategoryLabelResolver;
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

    public function testLoadReadsTheRetentionPolicy(): void
    {
        $result = new AttributeLoader()->load([AuditableModel::class]);
        $this->assertSame('P1Y', $result[AuditableModel::class]['max_age']);
        $this->assertSame(100, $result[AuditableModel::class]['max_entries']);

        // an explicit option wins key by key, an explicit null disables the attribute value
        $result = new AttributeLoader()->load([AuditableModel::class], [AuditableModel::class => ['max_entries' => null]]);
        $this->assertSame('P1Y', $result[AuditableModel::class]['max_age']);
        $this->assertNull($result[AuditableModel::class]['max_entries']);

        $result = new AttributeLoader()->load([AuditableModel::class], [AuditableModel::class => ['max_age' => 'P1M']]);
        $this->assertSame('P1M', $result[AuditableModel::class]['max_age']);
        $this->assertSame(100, $result[AuditableModel::class]['max_entries']);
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
        // ...but fills in the options that are not set explicitly
        $this->assertSame(['ROLE_ADMIN'], $result[AuditableModel::class]['roles']['view']);
        $this->assertContains('secret', $result[AuditableModel::class]['ignored_columns']);
    }

    public function testExplicitListsAreMergedWithTheAttributes(): void
    {
        $existing = [Account::class => ['ignored_columns' => ['username'], 'masks' => ['email' => 'hidden']]];
        $result = new AttributeLoader()->load([Account::class], $existing);

        $this->assertSame(['remember_token', 'username'], $result[Account::class]['ignored_columns']);
        $this->assertSame(['password' => 'hidden', 'email' => 'hidden'], $result[Account::class]['masks']);
    }

    public function testLoadReadsIgnoreAndMaskOnTheClass(): void
    {
        $result = new AttributeLoader()->load([Account::class]);

        $this->assertSame(['remember_token'], $result[Account::class]['ignored_columns']);
        $this->assertSame(['password' => 'hidden', 'email' => 'keyed_hash'], $result[Account::class]['masks']);
    }

    public function testIgnoreOnTheClassMustNameItsField(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('must name its field');

        new AttributeLoader()->load([ClassIgnoreWithoutField::class]);
    }

    public function testMaskOnTheClassMustNameItsField(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('must name its field');

        new AttributeLoader()->load([ClassMaskWithoutField::class]);
    }

    public function testLoadReadsDiffLabelsOnTheClassAndTheProperties(): void
    {
        $existing = [Product::class => [], RelabelledProduct::class => []];
        $result = new AttributeLoader()->load([Product::class, RelabelledProduct::class], $existing);

        $this->assertSame(['category_id' => CategoryLabelResolver::class, 'secret_category_id' => CategoryLabelResolver::class], $result[Product::class]['diff_label_resolvers']);
        // inherited, and a property-level attribute wins over a class-level one
        $this->assertSame(['category_id' => 'App\Resolver\OtherLabelResolver', 'secret_category_id' => CategoryLabelResolver::class], $result[RelabelledProduct::class]['diff_label_resolvers']);
    }

    public function testExplicitDiffLabelResolversAreMergedFieldByField(): void
    {
        $existing = [Product::class => ['diff_label_resolvers' => ['category_id' => 'App\Resolver\OtherLabelResolver', 'price' => 'App\Resolver\PriceLabelResolver']]];
        $result = new AttributeLoader()->load([Product::class], $existing);

        $this->assertSame([
            'category_id' => 'App\Resolver\OtherLabelResolver',
            'secret_category_id' => CategoryLabelResolver::class,
            'price' => 'App\Resolver\PriceLabelResolver',
        ], $result[Product::class]['diff_label_resolvers']);
    }

    public function testAClassLevelDiffLabelWinsOverAnInheritedPropertyLevelOne(): void
    {
        $result = new AttributeLoader()->load([ClassRelabelledProduct::class], [ClassRelabelledProduct::class => []]);

        $this->assertSame('App\Resolver\ChildLabelResolver', $result[ClassRelabelledProduct::class]['diff_label_resolvers']['category_id']);
    }

    public function testDiffLabelOnAPropertyCannotNameAField(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid #[DiffLabel] attribute on "'.PropertyDiffLabelWithField::class.'::$category": leave "field" out on a property, the property is the field.');

        new AttributeLoader()->load([PropertyDiffLabelWithField::class]);
    }

    public function testDiffLabelOnTheClassMustNameItsField(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('A #[DiffLabel] attribute on the class "'.ClassDiffLabelWithoutField::class.'" must name its field.');

        new AttributeLoader()->load([ClassDiffLabelWithoutField::class]);
    }

    public function testLoadReadsAuditRoots(): void
    {
        $result = new AttributeLoader()->load([RootedComment::class]);

        $this->assertSame(['post', 'post.author'], $result[RootedComment::class]['roots']);
    }

    public function testNoMasksNorRootsWithoutAttributes(): void
    {
        $result = new AttributeLoader()->load([AuditableModel::class]);

        $this->assertArrayNotHasKey('masks', $result[AuditableModel::class]);
        $this->assertArrayNotHasKey('roots', $result[AuditableModel::class]);
        $this->assertArrayNotHasKey('diff_label_resolvers', $result[AuditableModel::class]);
    }

    public function testAttributesOfAConfiguredClassApplyWithoutAuditable(): void
    {
        $result = new AttributeLoader()->load([UnmarkedAccount::class], [UnmarkedAccount::class => []]);
        $config = $result[UnmarkedAccount::class];

        $this->assertSame(['password' => 'hidden'], $config['masks']);
        $this->assertContains('remember_token', $config['ignored_columns']);
        $this->assertSame(['view' => ['ROLE_ADMIN']], $config['roles']);
        // enabled is left to the explicit configuration
        $this->assertArrayNotHasKey('enabled', $config);
    }

    public function testAClassWithoutAuditableIsNotAddedByItsOtherAttributes(): void
    {
        $this->assertSame([], new AttributeLoader()->load([UnmarkedAccount::class]));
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
