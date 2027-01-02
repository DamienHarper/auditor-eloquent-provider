<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Eloquent\Tests\Auditing;

use DH\Auditor\Masking\Masker;
use DH\Auditor\Model\Entry;
use DH\Auditor\Provider\Eloquent\Configuration;
use DH\Auditor\Provider\Eloquent\Persistence\Reader\Reader;
use DH\Auditor\Provider\Eloquent\Persistence\Schema\SchemaManager;
use DH\Auditor\Provider\Eloquent\Tests\Fixtures\Model\Product;
use DH\Auditor\Provider\Eloquent\Tests\Fixtures\Model\Tag;
use DH\Auditor\Provider\Eloquent\Tests\Fixtures\Resolver\CategoryLabelResolver;
use DH\Auditor\Provider\Eloquent\Tests\Traits\Schema\SchemaSetupTrait;
use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;

/**
 * #[DiffLabel], the "entity_label_resolver" option and the JSON deep diffs.
 *
 * @internal
 */
#[Small]
final class DiffFormatTest extends TestCase
{
    use SchemaSetupTrait;

    public function testDiffLabelsNeedTheLocator(): void
    {
        $product = $this->createProduct(['category_id' => 1]);

        $this->assertSame(['new' => 1, 'old' => null], $this->normalized($this->entries($product)[0]->getDiffs()['category_id']));
    }

    public function testTheValuesOfADiffLabelFieldAreLabelled(): void
    {
        $this->provider->setDiffLabelResolverLocator($this->locator());

        $product = $this->createProduct(['category_id' => 1]);
        $product->category_id = 2;
        $product->save();
        $product->category_id = 3;
        $product->save();

        [$noLabel, $update, $insert] = $this->entries($product);

        $this->assertSame(['new' => ['label' => 'Books', 'value' => 1], 'old' => null], $this->normalized($insert->getDiffs()['category_id']));
        $this->assertSame(['new' => ['label' => 'Electronics', 'value' => 2], 'old' => ['label' => 'Books', 'value' => 1]], $this->normalized($update->getDiffs()['category_id']));
        // the resolver has no label for 3: the value is recorded as is
        $this->assertSame(['new' => 3, 'old' => ['label' => 'Electronics', 'value' => 2]], $this->normalized($noLabel->getDiffs()['category_id']));
    }

    public function testAResolverMissingFromTheLocatorGivesNoLabel(): void
    {
        $this->provider->setDiffLabelResolverLocator(new Container());

        $product = $this->createProduct(['category_id' => 1]);

        $this->assertSame(['new' => 1, 'old' => null], $this->normalized($this->entries($product)[0]->getDiffs()['category_id']));
    }

    public function testAMaskedFieldGetsNoLabel(): void
    {
        $this->provider->setDiffLabelResolverLocator($this->locator());

        $product = $this->createProduct(['secret_category_id' => 1]);

        $this->assertSame(['new' => Masker::HIDDEN_VALUE, 'old' => null], $this->entries($product)[0]->getDiffs()['secret_category_id']);
    }

    public function testDiffLabelResolversCanBeConfigured(): void
    {
        $this->provider->setDiffLabelResolverLocator($this->locator());
        $this->configuration()->setEntities([Product::class => ['diff_label_resolvers' => ['price' => CategoryLabelResolver::class]]]);

        $product = $this->createProduct(['category_id' => 1, 'price' => 2]);
        $diffs = $this->entries($product)[0]->getDiffs();

        $this->assertSame(['label' => 'Electronics', 'value' => 2], $this->normalized($diffs['price'])['new']);
        // the resolvers of the attributes are kept
        $this->assertSame(['label' => 'Books', 'value' => 1], $this->normalized($diffs['category_id'])['new']);
    }

    public function testTheEntityLabelResolverLabelsTheSource(): void
    {
        $this->configuration()->setEntityLabelResolver(static fn (Model $model): ?string => 1 === (int) $model->getAttribute('category_id') ? 'Product in Books' : null);

        $labelled = $this->createProduct(['category_id' => 1]);
        $unlabelled = $this->createProduct(['category_id' => 2]);

        $this->assertSame('Product in Books', $this->entries($labelled)[0]->getDiffSource()['label']);
        // null keeps the default label
        $this->assertSame(Product::class.'#'.$unlabelled->getKey(), $this->entries($unlabelled)[0]->getDiffSource()['label']);
    }

    public function testTheEntityLabelResolverCanReturnAStringable(): void
    {
        $configuration = new Configuration(['entity_label_resolver' => static fn (Model $model): \Stringable => new class implements \Stringable {
            public function __toString(): string
            {
                return 'stringable label';
            }
        }]);
        $this->assertNotNull($configuration->getEntityLabelResolver());

        $this->configuration()->setEntityLabelResolver($configuration->getEntityLabelResolver());
        $product = $this->createProduct([]);

        $this->assertSame('stringable label', $this->entries($product)[0]->getDiffSource()['label']);

        $this->configuration()->setEntityLabelResolver(null);
        $this->assertNull($this->configuration()->getEntityLabelResolver());
    }

    public function testAJsonCastGivesADeepDiff(): void
    {
        $product = $this->createProduct(['options' => ['color' => 'red', 'size' => ['w' => 1, 'h' => 2], 'gone' => true, 'same' => ['a' => 1]]]);
        $product->options = ['color' => 'blue', 'size' => ['w' => 1, 'h' => 3], 'added' => ['x' => 1], 'same' => ['a' => 1]];
        $product->save();

        [$update, $insert] = $this->entries($product);

        $this->assertSame([
            'color' => ['new' => 'blue', 'old' => 'red'],
            'size' => ['h' => ['new' => 3, 'old' => 2]],
            'gone' => ['old' => true],
            'added' => ['x' => ['new' => 1]],
        ], $this->sorted($update->getDiffs()['options']));
        $this->assertSame(['options'], $this->deepDiffs($update));
        $this->assertTrue($update->isDeepDiff('options'));

        // an insert records every key as new
        $this->assertSame([
            'color' => ['new' => 'red'],
            'size' => ['w' => ['new' => 1], 'h' => ['new' => 2]],
            'gone' => ['new' => true],
            'same' => ['a' => ['new' => 1]],
        ], $this->sorted($insert->getDiffs()['options']));
    }

    public function testEveryJsonCastGivesADeepDiff(): void
    {
        $product = $this->createProduct([
            'settings' => ['a' => 1],
            'meta' => ['b' => 1],
            'tags' => ['one'],
        ]);
        $product->settings = ['a' => 2];
        $product->meta = ['b' => 2];
        $product->tags = ['one', 'two'];
        $product->save();

        $update = $this->entries($product)[0];
        $diffs = $update->getDiffs();

        $this->assertSame(['a' => ['new' => 2, 'old' => 1]], $diffs['settings']);
        $this->assertSame(['b' => ['new' => 2, 'old' => 1]], $diffs['meta']);
        $this->assertSame([1 => ['new' => 'two']], $diffs['tags']);
        $this->assertSame(['meta', 'settings', 'tags'], $this->deepDiffs($update));
    }

    public function testAJsonValueSetToNullRecordsEveryKeyAsOld(): void
    {
        $product = $this->createProduct(['options' => ['color' => 'red']]);
        $product->options = null;
        $product->save();

        $this->assertSame(['color' => ['old' => 'red']], $this->entries($product)[0]->getDiffs()['options']);
    }

    public function testAMaskedOrEncryptedJsonFieldGetsNoDeepDiff(): void
    {
        $product = $this->createProduct(['secret_options' => ['pin' => '1234']]);
        $product->secret_options = ['pin' => '5678'];
        $product->save();

        $update = $this->entries($product)[0];

        $this->assertSame(['new' => Masker::HIDDEN_VALUE, 'old' => Masker::HIDDEN_VALUE], $update->getDiffs()['secret_options']);
        $this->assertSame([], $this->deepDiffs($update));
        $this->assertFalse($update->isDeepDiff('secret_options'));
    }

    public function testAJsonScalarIsRecordedAsAFieldDiff(): void
    {
        Manager::table('products')->insert(['options' => '"plain"']);
        $product = Product::query()->firstOrFail();
        $product->options = ['color' => 'red'];
        $product->save();

        $this->assertSame(['new' => '{"color":"red"}', 'old' => '"plain"'], $this->entries($product)[0]->getDiffs()['options']);
    }

    public function testAnEmptyJsonValueGivesAnEmptyDeepDiff(): void
    {
        $product = $this->createProduct(['options' => []]);

        $insert = $this->entries($product)[0];

        $this->assertSame([], $insert->getDiffs()['options']);
        $this->assertSame(['options'], $this->deepDiffs($insert));
    }

    public function testARawValueThatIsNotJsonIsRecordedAsAFieldDiff(): void
    {
        $product = new Product();
        $product->setRawAttributes(['options' => 5]);
        $product->save();

        $this->assertSame(['new' => 5, 'old' => null], $this->normalized($this->entries($product)[0]->getDiffs()['options']));
    }

    public function testTheEntityLabelResolverWinsOverToString(): void
    {
        $this->configuration()->setEntities([Product::class => [], Tag::class => []]);
        new SchemaManager($this->provider)->updateAuditSchema();
        $this->configuration()->setEntityLabelResolver(static fn (Model $model): string => 'resolved');

        $tag = new Tag();
        $tag->title = 'php';
        $tag->save();

        $entries = new Reader($this->provider)->createQuery(Tag::class, ['object_id' => (string) $tag->getKey()])->execute();
        $this->assertSame('resolved', $entries[0]->getDiffSource()['label']);
    }

    public function testANullValueGetsNoLabel(): void
    {
        $this->provider->setDiffLabelResolverLocator(new class implements ContainerInterface {
            public function get(string $id): mixed
            {
                return static fn (mixed $value): string => 'always';
            }

            public function has(string $id): bool
            {
                return true;
            }
        });

        $product = $this->createProduct(['category_id' => 1]);
        $product->category_id = null;
        $product->save();

        [$update, $insert] = $this->entries($product);

        $this->assertSame(['label' => 'always', 'value' => 1], $this->normalized($insert->getDiffs()['category_id']['new']));
        $this->assertNull($insert->getDiffs()['category_id']['old']);
        $this->assertNull($update->getDiffs()['category_id']['new']);
    }

    public function testKeysOnlyReorderedAreNotAChange(): void
    {
        $product = $this->createProduct(['options' => ['a' => 1, 'b' => 2]]);
        $product->options = ['b' => 2, 'a' => 1];
        $product->save();

        // Eloquent takes the field for changed, the audit records no update
        $this->assertCount(1, $this->entries($product));
    }

    public function testTheSameJsonWrittenDifferentlyIsNotAChange(): void
    {
        Manager::table('products')->insert(['options' => '{"color": "red"}']);
        $product = Product::query()->firstOrFail();
        $product->options = ['color' => 'red'];
        $product->category_id = 1;
        $product->save();

        $diffs = $this->entries($product)[0]->getDiffs();

        $this->assertArrayNotHasKey('options', $diffs);
        $this->assertArrayHasKey('category_id', $diffs);
    }

    private function locator(): ContainerInterface
    {
        return new class implements ContainerInterface {
            public function get(string $id): mixed
            {
                return new $id();
            }

            public function has(string $id): bool
            {
                return CategoryLabelResolver::class === $id;
            }
        };
    }

    private function configuration(): Configuration
    {
        $configuration = $this->provider->getConfiguration();
        $this->assertInstanceOf(Configuration::class, $configuration);

        return $configuration;
    }

    /**
     * @param array<string, mixed> $attributes
     */
    private function createProduct(array $attributes): Product
    {
        $product = new Product();
        foreach ($attributes as $attribute => $value) {
            $product->{$attribute} = $value;
        }

        $product->save();

        return $product;
    }

    /**
     * @return list<Entry>
     */
    private function entries(Product $product): array
    {
        return new Reader($this->provider)->createQuery(Product::class, ['object_id' => (string) $product->getKey(), 'page_size' => null])->execute();
    }

    /**
     * @return list<string>
     */
    private function deepDiffs(Entry $entry): array
    {
        $raw = Manager::table('products_audit')->where('id', $entry->id)->value('diffs');
        $diffs = json_decode(\is_string($raw) ? $raw : '{}', true, 512, JSON_THROW_ON_ERROR);
        $deepDiffs = \is_array($diffs) && \is_array($diffs['deep_diffs'] ?? null) ? $diffs['deep_diffs'] : [];
        sort($deepDiffs);

        return $deepDiffs;
    }

    /**
     * Integer values read back as strings by some drivers are compared as integers, and the keys in a fixed order.
     */
    private function normalized(mixed $diff): mixed
    {
        if (!\is_array($diff)) {
            return is_numeric($diff) ? (int) $diff : $diff;
        }

        ksort($diff);

        return \array_map($this->normalized(...), $diff);
    }

    /**
     * MySQL and MariaDB do not keep the order of the keys of a JSON column.
     *
     * @param array<array-key, mixed> $diff
     *
     * @return array<array-key, mixed>
     */
    private function sorted(array $diff): array
    {
        $expectedOrder = ['color', 'size', 'w', 'h', 'gone', 'added', 'x', 'same', 'a'];
        $rank = static fn (int|string $key): int => \is_int($position = array_search($key, $expectedOrder, true)) ? $position : 99;
        uksort($diff, static fn (int|string $a, int|string $b): int => $rank($a) <=> $rank($b));

        return \array_map(fn (mixed $value): mixed => \is_array($value) && !\array_key_exists('new', $value) && !\array_key_exists('old', $value) ? $this->sorted($value) : $value, $diff);
    }

    private function configureEntities(): void
    {
        $this->configuration()->setEntities([Product::class => []]);
    }

    private function setupEntitySchemas(): void
    {
        Manager::schema()->create('products', static function (Blueprint $table): void {
            $table->increments('id');
            $table->unsignedInteger('category_id')->nullable();
            $table->unsignedInteger('secret_category_id')->nullable();
            $table->unsignedInteger('price')->nullable();
            $table->text('options')->nullable();
            $table->text('settings')->nullable();
            $table->text('meta')->nullable();
            $table->text('tags')->nullable();
            $table->text('secret_options')->nullable();
            $table->text('encrypted_options')->nullable();
        });
        Manager::schema()->create('tags', static function (Blueprint $table): void {
            $table->increments('id');
            $table->string('title', 255);
        });
    }
}
