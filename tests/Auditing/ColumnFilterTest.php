<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Eloquent\Tests\Auditing;

use DH\Auditor\Model\Entry;
use DH\Auditor\Provider\Eloquent\Auditing\IgnoredColumnsResolverInterface;
use DH\Auditor\Provider\Eloquent\Configuration;
use DH\Auditor\Provider\Eloquent\Persistence\Reader\Reader;
use DH\Auditor\Provider\Eloquent\Tests\Fixtures\Model\Post;
use DH\Auditor\Provider\Eloquent\Tests\Traits\Schema\SchemaSetupTrait;
use Illuminate\Database\Capsule\Manager;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;

/**
 * The "audited_columns" entity option and the "ignored_columns_resolver" provider option.
 *
 * @internal
 */
#[Small]
final class ColumnFilterTest extends TestCase
{
    use SchemaSetupTrait;

    public function testEveryAttributeIsAuditedWithoutAllowlist(): void
    {
        $diffs = $this->entries($this->createPost())[0]->getDiffs();

        // the generated key is in the "source", not in the changes
        $this->assertSame(['author_id', 'body', 'title'], $this->sortedKeys($diffs));
    }

    public function testOnlyTheAllowlistedAttributesAreAudited(): void
    {
        $this->configure([Post::class => ['audited_columns' => ['title']]]);

        $post = $this->createPost();
        $post->body = 'Another body';
        $post->save();
        $post->title = 'Another title';
        $post->save();

        $entries = $this->entries($post);

        // the update of the body alone writes no entry
        $this->assertCount(2, $entries);
        $this->assertSame(['title'], array_keys($entries[0]->getDiffs()));
        $this->assertSame(['title'], array_keys($entries[1]->getDiffs()));
    }

    public function testAnIgnoredAttributeIsNotAuditedEvenWhenAllowlisted(): void
    {
        $this->configure([Post::class => ['audited_columns' => ['title', 'body'], 'ignored_columns' => ['body']]]);

        $diffs = $this->entries($this->createPost())[0]->getDiffs();

        $this->assertSame(['title'], array_keys($diffs));
    }

    public function testAGloballyIgnoredAttributeIsNotAuditedEvenWhenAllowlisted(): void
    {
        // "created_at" is ignored for every entity (see createAndInitEloquentProvider())
        $this->configure([Post::class => ['audited_columns' => ['title', 'created_at']]]);

        $diffs = $this->entries($this->createPost())[0]->getDiffs();

        $this->assertSame(['title'], array_keys($diffs));
    }

    public function testAnAllowlistedGeneratedKeyIsAudited(): void
    {
        $this->configure([Post::class => ['audited_columns' => ['id', 'title']]]);

        $post = $this->createPost();

        $this->assertSame(['id', 'title'], $this->sortedKeys($this->entries($post)[0]->getDiffs()));
    }

    public function testAnEmptyAllowlistAuditsNoAttribute(): void
    {
        $this->configure([Post::class => ['audited_columns' => []]]);

        $post = $this->createPost();
        $post->title = 'Another title';
        $post->save();

        $entries = $this->entries($post);

        // the insert is still recorded, without changes; the update is not
        $this->assertCount(1, $entries);
        $this->assertSame([], $entries[0]->getDiffs());
    }

    public function testTheResolverIgnoresAttributesPerModel(): void
    {
        $seen = [];
        $this->configuration()->setIgnoredColumnsResolver(static function (Model $model) use (&$seen): array {
            $seen[] = $model;

            return 'Draft' === $model->getAttribute('title') ? ['body'] : [];
        });

        $draft = $this->createPost('Draft');
        $published = $this->createPost('Published');

        $this->assertSame(['author_id', 'title'], $this->sortedKeys($this->entries($draft)[0]->getDiffs()));
        $this->assertSame(['author_id', 'body', 'title'], $this->sortedKeys($this->entries($published)[0]->getDiffs()));
        $this->assertContains($draft, $seen);
        $this->assertContains($published, $seen);
    }

    public function testTheResolverCanBeAnInvokableClass(): void
    {
        $this->configuration()->setIgnoredColumnsResolver(new class implements IgnoredColumnsResolverInterface {
            public function __invoke(Model $model): array
            {
                return ['body', 'author_id'];
            }
        });

        $this->assertSame(['title'], array_keys($this->entries($this->createPost())[0]->getDiffs()));
    }

    public function testTheResolverCannotAuditAnAttributeOutsideTheAllowlist(): void
    {
        $this->configure([Post::class => ['audited_columns' => ['title']]]);
        $this->configuration()->setIgnoredColumnsResolver(static fn (Model $model): array => ['title']);

        $post = $this->createPost();
        $post->title = 'Another title';
        $post->body = 'Another body';
        $post->save();

        $entries = $this->entries($post);

        $this->assertCount(1, $entries);
        $this->assertSame([], $entries[0]->getDiffs());
    }

    public function testTheResolverIsGivenAsAnOption(): void
    {
        $resolver = static fn (Model $model): array => ['body'];
        $configuration = new Configuration(['ignored_columns_resolver' => $resolver]);

        $this->assertSame($resolver, $configuration->getIgnoredColumnsResolver());

        $configuration->setIgnoredColumnsResolver(null);
        $this->assertNull($configuration->getIgnoredColumnsResolver());
        $this->assertSame([], $configuration->resolveIgnoredColumns(new Post()));
    }

    public function testTheResolverMustReturnAnArray(): void
    {
        $configuration = new Configuration(['ignored_columns_resolver' => static fn (Model $model): string => 'body']);

        $this->expectException(\UnexpectedValueException::class);
        $this->expectExceptionMessage('The ignored columns resolver must return an array of attribute names, string returned for "'.Post::class.'".');

        $configuration->resolveIgnoredColumns(new Post());
    }

    public function testTheResolverMustReturnAttributeNames(): void
    {
        $configuration = new Configuration(['ignored_columns_resolver' => static fn (Model $model): array => ['body', 42]]);

        $this->expectException(\UnexpectedValueException::class);
        $this->expectExceptionMessage('The ignored columns resolver must return an array of attribute names, an array holding int returned for "'.Post::class.'".');

        $configuration->resolveIgnoredColumns(new Post());
    }

    public function testIsAuditedFieldAppliesTheAllowlist(): void
    {
        $this->configure([Post::class => ['audited_columns' => ['title', 'body'], 'ignored_columns' => ['body']]]);

        $this->assertTrue($this->provider->isAuditedField(Post::class, 'title'));
        // ignored, although allowlisted
        $this->assertFalse($this->provider->isAuditedField(Post::class, 'body'));
        // not allowlisted
        $this->assertFalse($this->provider->isAuditedField(Post::class, 'author_id'));
    }

    public function testIsAuditedFieldAppliesTheResolverToAModel(): void
    {
        $this->configuration()->setIgnoredColumnsResolver(static fn (Model $model): array => ['body']);

        $this->assertFalse($this->provider->isAuditedField(new Post(), 'body'));
        $this->assertTrue($this->provider->isAuditedField(new Post(), 'title'));
        // without a model, the resolver cannot be applied
        $this->assertTrue($this->provider->isAuditedField(Post::class, 'body'));
    }

    private function configuration(): Configuration
    {
        $configuration = $this->provider->getConfiguration();
        $this->assertInstanceOf(Configuration::class, $configuration);

        return $configuration;
    }

    /**
     * @param array<string, array<string, mixed>> $entities
     */
    private function configure(array $entities): void
    {
        $this->configuration()->setEntities($entities);
    }

    private function createPost(string $title = 'A post'): Post
    {
        $post = new Post();
        $post->title = $title;
        $post->body = 'A body';
        $post->author_id = 1;
        $post->created_at = new \DateTimeImmutable('2026-12-08 10:00:00');
        $post->save();

        return $post;
    }

    /**
     * @return list<Entry>
     */
    private function entries(Post $post): array
    {
        return new Reader($this->provider)->createQuery(Post::class, ['object_id' => (string) $post->getKey(), 'page_size' => null])->execute();
    }

    /**
     * @param array<string, mixed> $diffs
     *
     * @return list<string>
     */
    private function sortedKeys(array $diffs): array
    {
        $keys = \array_map(\strval(...), array_keys($diffs));
        sort($keys);

        return $keys;
    }

    private function createAndInitEloquentProvider(): void
    {
        $this->provider = $this->createEloquentProvider($this->createProviderConfiguration(['ignored_columns' => ['created_at']]));
    }

    private function configureEntities(): void
    {
        $this->configure([Post::class => []]);
    }

    private function setupEntitySchemas(): void
    {
        Manager::schema()->create('posts', static function (Blueprint $table): void {
            $table->increments('id');
            $table->string('title', 255);
            $table->text('body');
            $table->dateTime('created_at')->nullable();
            $table->unsignedInteger('author_id')->nullable();
            $table->softDeletes();
        });
    }
}
