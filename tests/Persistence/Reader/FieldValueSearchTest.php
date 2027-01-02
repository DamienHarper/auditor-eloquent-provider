<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Eloquent\Tests\Persistence\Reader;

use DH\Auditor\Provider\Eloquent\Persistence\Reader\Reader;
use DH\Auditor\Provider\Eloquent\Tests\Fixtures\Model\Product;
use DH\Auditor\Provider\Eloquent\Tests\Traits\Schema\SchemaSetupTrait;
use DH\Auditor\Reader\EntryCriteria;
use DH\Auditor\Reader\FieldValue;
use DH\Auditor\Reader\ValueSide;
use Illuminate\Database\Capsule\Manager;
use Illuminate\Database\Schema\Blueprint;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;

/**
 * The "fieldValues" criterion on labelled values (#[DiffLabel]) and booleans, as the provider records them.
 *
 * @internal
 */
#[Small]
final class FieldValueSearchTest extends TestCase
{
    use SchemaSetupTrait;

    public function testALabelledValueIsComparedWithItsRawValue(): void
    {
        $this->assertSame(['insert'], $this->types(new FieldValue('category_id', 1)));
        $this->assertSame(['update'], $this->types(new FieldValue('category_id', 1, ValueSide::Old)));
        $this->assertSame(['update'], $this->types(new FieldValue('category_id', '2')));
        $this->assertSame([], $this->types(new FieldValue('category_id', 'Books')), 'Not by its label.');
    }

    public function testABooleanMatchesTheRawValueOfItsColumn(): void
    {
        // the old value is the one read from the database (0 or 1 on SQLite and MySQL), the new one the boolean set
        $this->assertSame(['update'], $this->types(new FieldValue('active', false, ValueSide::Old)));
        $this->assertSame(['update'], $this->types(new FieldValue('active', true)));
        $this->assertSame(['insert'], $this->types(new FieldValue('active', false)));
        $this->assertSame([], $this->types(new FieldValue('active', true, ValueSide::Old)));
    }

    /**
     * Types of the entries matching the value, most recent first.
     *
     * @return list<string>
     */
    private function types(FieldValue $value): array
    {
        $page = new Reader($this->provider)->find(new EntryCriteria(entities: [Product::class], fieldValues: [$value]));

        return \array_map(static fn ($entry): string => $entry->type, $page->entries);
    }

    private function configureEntities(): void
    {
        $this->provider->getConfiguration()->setEntities([Product::class => []]);
    }

    private function setupEntitySchemas(): void
    {
        Manager::schema()->create('products', static function (Blueprint $table): void {
            $table->increments('id');
            $table->unsignedInteger('category_id')->nullable();
            $table->boolean('active')->default(false);
        });
    }

    private function setupEntities(): void
    {
        $this->provider->setDiffLabelResolverLocator(new class implements ContainerInterface {
            public function get(string $id): mixed
            {
                return new $id();
            }

            public function has(string $id): bool
            {
                return class_exists($id);
            }
        });

        $product = new Product();
        $product->forceFill(['category_id' => 1, 'active' => false])->save();

        // read back: the original values are those of the database
        $product = Product::query()->findOrFail($product->getKey());
        $product->forceFill(['category_id' => 2, 'active' => true])->save();
    }
}
