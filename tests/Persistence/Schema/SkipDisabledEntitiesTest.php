<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Eloquent\Tests\Persistence\Schema;

use DH\Auditor\Exception\InvalidArgumentException;
use DH\Auditor\Provider\Eloquent\Configuration;
use DH\Auditor\Provider\Eloquent\Persistence\Reader\Reader;
use DH\Auditor\Provider\Eloquent\Persistence\Schema\SchemaManager;
use DH\Auditor\Provider\Eloquent\Tests\Fixtures\Model\Author;
use DH\Auditor\Provider\Eloquent\Tests\Fixtures\Model\DisabledModel;
use DH\Auditor\Provider\Eloquent\Tests\Fixtures\Model\Post;
use DH\Auditor\Provider\Eloquent\Tests\Traits\Schema\SchemaSetupTrait;
use Illuminate\Database\Capsule\Manager;
use Illuminate\Database\Schema\Blueprint;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;

/**
 * The "skip_disabled_entities" option.
 *
 * @internal
 */
#[Small]
final class SkipDisabledEntitiesTest extends TestCase
{
    use SchemaSetupTrait;

    public function testTheOptionIsOffByDefault(): void
    {
        $configuration = new Configuration(['entities' => [Post::class => ['enabled' => false]]]);

        $this->assertFalse($configuration->isSkipDisabledEntitiesEnabled());
        $this->assertFalse($configuration->isAuditTableSkipped(Post::class));
    }

    public function testADisabledEntityGetsNoAuditTable(): void
    {
        $schema = Manager::schema();

        $this->assertTrue($schema->hasTable('authors_audit'));
        $this->assertFalse($schema->hasTable('posts_audit'));
        $this->assertTrue($this->provider->hasAuditTable(Author::class));
        $this->assertFalse($this->provider->hasAuditTable(Post::class));
        $this->assertFalse($this->provider->hasAuditTable(\stdClass::class));
    }

    public function testADisabledEntityStillGetsAnAuditTableWithoutTheOption(): void
    {
        $this->provider = $this->createEloquentProvider($this->createProviderConfiguration());
        $this->configureEntities();
        new SchemaManager($this->provider)->updateAuditSchema();

        $this->assertTrue(Manager::schema()->hasTable('posts_audit'));
        $this->assertTrue($this->provider->hasAuditTable(Post::class));
    }

    public function testAuditingCannotBeEnabledForASkippedEntity(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('Auditing cannot be enabled for "'.Post::class.'": it is disabled by its configuration and has no audit table since the "skip_disabled_entities" option is on.');

        $this->configuration()->enableAuditFor(Post::class);
    }

    public function testAnEntityDisabledAtRuntimeKeepsItsAuditTable(): void
    {
        $this->configuration()->disableAuditFor(Author::class);

        $this->assertFalse($this->provider->isAudited(Author::class));
        $this->assertFalse($this->configuration()->isAuditTableSkipped(Author::class));
        $this->assertTrue($this->provider->hasAuditTable(Author::class));

        // and can be enabled again
        $this->configuration()->enableAuditFor(Author::class);
        $this->assertTrue($this->provider->isAudited(Author::class));
    }

    public function testAnEntityDisabledAtRuntimeBeforeTheSnapshotKeepsItsAuditTable(): void
    {
        // the configured state is taken before the change, even when nothing read the configuration yet
        $configuration = new Configuration([
            'skip_disabled_entities' => true,
            'entities' => [Author::class => [], Post::class => ['enabled' => false]],
        ]);
        $provider = $this->createEloquentProvider($configuration);

        $configuration->disableAuditFor(Author::class);

        $this->assertFalse($configuration->isAuditTableSkipped(Author::class));
        $this->assertTrue($configuration->isAuditTableSkipped(Post::class));
        $this->assertTrue($provider->hasAuditTable(Author::class));
    }

    public function testAModelDisabledByItsAttributeIsSkipped(): void
    {
        $configuration = new Configuration([
            'skip_disabled_entities' => true,
            'entities' => [DisabledModel::class => []],
        ]);

        // the attributes are read even before the provider is set
        $this->assertTrue($configuration->isAuditTableSkipped(DisabledModel::class));

        $this->createEloquentProvider($configuration);

        $this->assertTrue($configuration->isAuditTableSkipped(DisabledModel::class));
    }

    public function testAnEntityDisabledAtRuntimeBeforeTheProviderIsSetKeepsItsAuditTable(): void
    {
        $configuration = new Configuration([
            'skip_disabled_entities' => true,
            'entities' => [Author::class => [], DisabledModel::class => []],
        ]);

        $configuration->disableAuditFor(Author::class);

        $provider = $this->createEloquentProvider($configuration);

        $this->assertFalse($provider->isAudited(Author::class));
        $this->assertFalse($configuration->isAuditTableSkipped(Author::class));
        $this->assertTrue($configuration->isAuditTableSkipped(DisabledModel::class));
    }

    public function testNoRootIndexForSkippedEntitiesOnly(): void
    {
        $this->configuration()->setEntities([
            Author::class => [],
            Post::class => ['enabled' => false, 'roots' => ['author']],
        ]);

        new SchemaManager($this->provider)->updateAuditSchema();

        $this->assertFalse(Manager::schema()->hasTable($this->configuration()->getRootIndexTableName()));

        // an entity with roots and an audit table gets it
        $this->configuration()->setEntities([
            Author::class => [],
            Post::class => ['roots' => ['author']],
        ]);
        new SchemaManager($this->provider)->updateAuditSchema();

        $this->assertTrue(Manager::schema()->hasTable($this->configuration()->getRootIndexTableName()));
    }

    public function testTheHistoryOfARootSkipsTheSkippedEntities(): void
    {
        $this->configuration()->setEntities([
            Author::class => [],
            Post::class => ['enabled' => false, 'roots' => ['author']],
        ]);

        $reader = new Reader($this->provider);

        // neither the skipped root nor the skipped entity indexed under a root is queried
        $this->assertSame([], iterator_to_array($reader->createRootQuery(Post::class, 1)->iterate(), false));
        $this->assertSame([], iterator_to_array($reader->createRootQuery(Author::class, 1)->iterate(), false));
        $this->assertSame([Author::class], $reader->getReadableEntities(), 'A skipped model is not readable.');
    }

    public function testNewEntitiesTakeANewSnapshot(): void
    {
        $this->configuration()->setEntities([Author::class => ['enabled' => false], Post::class => []]);

        $this->assertTrue($this->configuration()->isAuditTableSkipped(Author::class));
        $this->assertFalse($this->configuration()->isAuditTableSkipped(Post::class));
    }

    public function testTheReaderRefusesASkippedEntity(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Entity '.Post::class.' has no audit table ("skip_disabled_entities" option).');

        new Reader($this->provider)->createQuery(Post::class);
    }

    public function testTheReaderSkipsASkippedEntityInATransaction(): void
    {
        $author = new Author();
        $author->fullname = 'John';
        $author->email = 'john@example.com';
        $author->save();

        $reader = new Reader($this->provider);
        $transactionId = $reader->createQuery(Author::class, ['page_size' => null])->execute()[0]->transactionId;
        $this->assertIsString($transactionId);

        $this->assertSame([Author::class], array_keys($reader->getAuditsByTransactionId($transactionId)));
    }

    private function configuration(): Configuration
    {
        $configuration = $this->provider->getConfiguration();
        $this->assertInstanceOf(Configuration::class, $configuration);

        return $configuration;
    }

    private function createAndInitEloquentProvider(): void
    {
        $this->provider = $this->createEloquentProvider($this->createProviderConfiguration(['skip_disabled_entities' => true]));
    }

    private function configureEntities(): void
    {
        $this->configuration()->setEntities([
            Author::class => [],
            Post::class => ['enabled' => false],
        ]);
    }

    private function setupEntitySchemas(): void
    {
        $schema = Manager::schema();
        $schema->create('authors', static function (Blueprint $table): void {
            $table->increments('id');
            $table->string('fullname', 255);
            $table->string('email', 255);
        });
        $schema->create('posts', static function (Blueprint $table): void {
            $table->increments('id');
            $table->string('title', 255);
            $table->text('body');
            $table->dateTime('created_at')->nullable();
            $table->unsignedInteger('author_id')->nullable();
            $table->softDeletes();
        });
    }
}
