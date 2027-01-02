<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Eloquent\Tests\Auditing;

use DH\Auditor\Masking\Masker;
use DH\Auditor\Model\Entry;
use DH\Auditor\Provider\Eloquent\Configuration;
use DH\Auditor\Provider\Eloquent\Persistence\Reader\Reader;
use DH\Auditor\Provider\Eloquent\Persistence\Schema\SchemaManager;
use DH\Auditor\Provider\Eloquent\Tests\Fixtures\Model\Account;
use DH\Auditor\Provider\Eloquent\Tests\Fixtures\Model\Country;
use DH\Auditor\Provider\Eloquent\Tests\Fixtures\Model\Post;
use DH\Auditor\Provider\Eloquent\Tests\Traits\Schema\SchemaSetupTrait;
use Illuminate\Database\Capsule\Manager;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[Small]
final class FullSnapshotOnRemoveTest extends TestCase
{
    use SchemaSetupTrait;

    public function testTheOptionIsOffByDefault(): void
    {
        $this->assertFalse(new Configuration([])->isFullSnapshotOnRemoveEnabled());
        $this->assertTrue(new Configuration(['full_snapshot_on_remove' => true])->isFullSnapshotOnRemoveEnabled());
    }

    public function testAHardDeleteRecordsEveryAuditedAttribute(): void
    {
        // a model read from the database holds all its columns
        $post = Post::findOrFail($this->createPost()->getKey());
        $id = $post->getKey();
        $post->forceDelete();

        $entry = $this->removal(Post::class, $post);
        $diffs = $entry->getDiffs();
        ksort($diffs);

        $this->assertSame([
            'author_id' => ['new' => null, 'old' => 3],
            'body' => ['new' => null, 'old' => 'A body'],
            'created_at' => ['new' => null, 'old' => '2026-12-08 10:00:00'],
            'deleted_at' => ['new' => null, 'old' => null],
            'title' => ['new' => null, 'old' => 'A post'],
        ], $this->normalized($diffs));
        $this->assertSame((int) $id, $entry->getDiffSource()['id']);
    }

    public function testAnAllowlistedGeneratedKeyIsPartOfTheSnapshot(): void
    {
        $this->configuration()->setEntities([Post::class => ['audited_columns' => ['id', 'title']]]);

        $post = Post::findOrFail($this->createPost()->getKey());
        $post->forceDelete();

        $this->assertSame(['id', 'title'], array_keys($this->normalized($this->removal(Post::class, $post)->getDiffs())));
    }

    public function testANaturalKeyIsRecorded(): void
    {
        $this->configuration()->setEntities([Country::class => []]);

        $country = new Country();
        $country->code = 'FR';
        $country->name = 'France';
        $country->save();
        $country->delete();

        $entries = new Reader($this->provider)->createQuery(Country::class, ['object_id' => 'FR', 'page_size' => null])->execute();
        [$removal, $insert] = $entries;

        // a natural key is not generated: it is a change of the insert, and part of the snapshot
        $this->assertSame(['new' => 'FR', 'old' => null], $insert->getDiffs()['code']);
        $this->assertSame(['new' => null, 'old' => 'FR'], $removal->getDiffs()['code']);
        $this->assertSame(['new' => null, 'old' => 'France'], $removal->getDiffs()['name']);
    }

    public function testTheSnapshotHoldsTheStoredValues(): void
    {
        $post = Post::findOrFail($this->createPost()->getKey());
        $post->title = 'Unsaved title';
        $post->forceDelete();

        // the unsaved change is not written by the removal
        $this->assertSame(['new' => null, 'old' => 'A post'], $this->removal(Post::class, $post)->getDiffs()['title']);
    }

    public function testASoftDeleteThenAForceDeleteKeepTheFirstSnapshot(): void
    {
        $post = Post::findOrFail($this->createPost()->getKey());

        Manager::connection()->transaction(static function () use ($post): void {
            $post->delete();
            $post->forceDelete();
        });

        // one remove entry, for the soft delete: its snapshot is taken before the deletion date is set
        $entry = $this->removal(Post::class, $post);
        $this->assertSame(['new' => null, 'old' => null], $entry->getDiffs()['deleted_at']);
        $this->assertSame(['soft_delete' => true], $entry->extraData);
    }

    public function testTheSnapshotHoldsTheAttributesOfTheModel(): void
    {
        $post = $this->createPost();
        $post->forceDelete();

        // a model created in the process holds the attributes it was given (and its key), not the columns left to
        // their default value
        $this->assertArrayNotHasKey('deleted_at', $this->removal(Post::class, $post)->getDiffs());
    }

    public function testASoftDeleteRecordsTheAttributesBeforeTheRemoval(): void
    {
        $post = Post::findOrFail($this->createPost()->getKey());
        $post->delete();

        $entry = $this->removal(Post::class, $post);

        // the deletion date set by the soft delete is not part of the snapshot
        $this->assertSame(['new' => null, 'old' => null], $entry->getDiffs()['deleted_at']);
        $this->assertSame(['new' => null, 'old' => 'A post'], $entry->getDiffs()['title']);
        $this->assertSame(['soft_delete' => true], $entry->extraData);
    }

    public function testTheSnapshotLeavesOutTheAttributesThatAreNotAudited(): void
    {
        $this->configuration()->setEntities([
            Post::class => ['audited_columns' => ['title', 'body', 'author_id'], 'ignored_columns' => ['body']],
        ]);
        $this->configuration()->setIgnoredColumnsResolver(static fn (Model $model): array => ['author_id']);

        $post = $this->createPost();
        $post->forceDelete();

        $this->assertSame(['title'], array_keys($this->removal(Post::class, $post)->getDiffs()));
    }

    public function testTheSnapshotMasksTheValues(): void
    {
        $this->configuration()->setMaskSecret('s3cr3t');
        $this->configuration()->setEntities([Account::class => []]);

        $account = new Account();
        $account->username = 'luke';
        $account->email = 'luke@example.com';
        $account->password = 'a-password-hash';
        $account->remember_token = 'token';
        $account->save();
        $account->delete();

        $diffs = $this->removal(Account::class, $account)->getDiffs();

        $this->assertSame(['new' => null, 'old' => Masker::HIDDEN_VALUE], $diffs['password']);
        $this->assertSame(['new' => null, 'old' => hash_hmac('sha256', 'luke@example.com', 's3cr3t')], $diffs['email']);
        $this->assertSame(['new' => null, 'old' => 'luke'], $diffs['username']);
        $this->assertArrayNotHasKey('remember_token', $diffs);
    }

    public function testTheSnapshotIsWrittenInTheTransactionOfTheRemoval(): void
    {
        $post = $this->createPost();
        $connection = Manager::connection();

        $connection->transaction(static function () use ($post): void {
            $post->title = 'Renamed';
            $post->save();
            $post->forceDelete();
        });

        // the snapshot holds the attributes as they were right before the removal
        $this->assertSame(['new' => null, 'old' => 'Renamed'], $this->removal(Post::class, $post)->getDiffs()['title']);
    }

    private function configuration(): Configuration
    {
        $configuration = $this->provider->getConfiguration();
        $this->assertInstanceOf(Configuration::class, $configuration);

        return $configuration;
    }

    private function createPost(): Post
    {
        $post = new Post();
        $post->title = 'A post';
        $post->body = 'A body';
        $post->author_id = 3;
        $post->created_at = new \DateTimeImmutable('2026-12-08 10:00:00');
        $post->save();

        return $post;
    }

    /**
     * @param class-string $class
     */
    private function removal(string $class, Model $model): Entry
    {
        $entries = new Reader($this->provider)->createQuery($class, ['object_id' => (string) $model->getKey(), 'type' => 'remove', 'page_size' => null])->execute();
        $this->assertCount(1, $entries);

        return $entries[0];
    }

    /**
     * Integers read back as strings by some PDO drivers are compared as integers.
     *
     * @param array<string, mixed> $diffs
     *
     * @return array<string, mixed>
     */
    private function normalized(array $diffs): array
    {
        return \array_map(static fn (mixed $diff): mixed => \is_array($diff) && is_numeric($diff['old'] ?? null) ? ['new' => $diff['new'], 'old' => (int) $diff['old']] : $diff, $diffs);
    }

    private function createAndInitEloquentProvider(): void
    {
        $this->provider = $this->createEloquentProvider($this->createProviderConfiguration(['full_snapshot_on_remove' => true]));
    }

    private function configureEntities(): void
    {
        $this->configuration()->setEntities([Post::class => []]);
    }

    private function setupEntitySchemas(): void
    {
        $schema = Manager::schema();
        $schema->create('posts', static function (Blueprint $table): void {
            $table->increments('id');
            $table->string('title', 255);
            $table->text('body');
            $table->dateTime('created_at')->nullable();
            $table->unsignedInteger('author_id')->nullable();
            $table->softDeletes();
        });
        $schema->create('countries', static function (Blueprint $table): void {
            $table->string('code', 2)->primary();
            $table->string('name');
        });
        $schema->create('accounts', static function (Blueprint $table): void {
            $table->increments('id');
            $table->string('username');
            $table->string('email');
            $table->string('password')->nullable();
            $table->string('remember_token')->nullable();
        });
    }

    private function setupAuditSchemas(): void
    {
        // Account and Country are only audited by one test: their audit tables are created up front
        $this->configuration()->setMaskSecret('s3cr3t');
        $this->configuration()->setEntities([Post::class => [], Account::class => [], Country::class => []]);
        new SchemaManager($this->provider)->updateAuditSchema();
        $this->configuration()->setEntities([Post::class => []]);
    }
}
