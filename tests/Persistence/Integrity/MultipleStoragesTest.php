<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Eloquent\Tests\Persistence\Integrity;

use DH\Auditor\Exception\InvalidArgumentException;
use DH\Auditor\Integrity\Checkpoint;
use DH\Auditor\Integrity\KeyPair;
use DH\Auditor\Integrity\Violation;
use DH\Auditor\Integrity\ViolationKind;
use DH\Auditor\Provider\Eloquent\Configuration;
use DH\Auditor\Provider\Eloquent\EloquentProvider;
use DH\Auditor\Provider\Eloquent\Persistence\Integrity\IntegrityManager;
use DH\Auditor\Provider\Eloquent\Persistence\Schema\SchemaManager;
use DH\Auditor\Provider\Eloquent\Service\AuditingService;
use DH\Auditor\Provider\Eloquent\Service\StorageService;
use DH\Auditor\Provider\Eloquent\Tests\Fixtures\Integrity\CaseAuthor;
use DH\Auditor\Provider\Eloquent\Tests\Fixtures\Integrity\HomonymAuthor;
use DH\Auditor\Provider\Eloquent\Tests\Fixtures\Integrity\Writer;
use DH\Auditor\Provider\Eloquent\Tests\Fixtures\Model\Author;
use DH\Auditor\Provider\Eloquent\Tests\Fixtures\Model\Tag;
use DH\Auditor\Provider\Eloquent\Tests\Traits\AuditorTrait;
use DH\Auditor\Provider\Eloquent\Tests\Traits\ProviderConfigurationTrait;
use Illuminate\Database\Capsule\Manager;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Events\Dispatcher;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;

/**
 * Chained audit tables stored by two storages, each on the connection of the models it audits: Author on the default
 * connection, Writer or HomonymAuthor on the second one (two SQLite databases in memory).
 *
 * @internal
 */
#[Small]
final class MultipleStoragesTest extends TestCase
{
    use AuditorTrait;
    use ProviderConfigurationTrait;

    private EloquentProvider $provider;

    protected function tearDown(): void
    {
        $this->provider->reset();
        Manager::connection()->disconnect();
        Manager::connection('second')->disconnect();

        parent::tearDown();
    }

    public function testEachStorageKeepsTheChainsAndCheckpointsOfItsTables(): void
    {
        $this->build(Writer::class);
        new SchemaManager($this->provider)->updateAuditSchema();

        Author::query()->create(['fullname' => 'John Doe', 'email' => 'john@example.com']);
        Writer::query()->create(['name' => 'Jane Doe']);

        $manager = new IntegrityManager($this->provider);
        $tables = $manager->getChainedTables();
        $this->assertSame(['authors_audit', 'writers_audit'], array_keys($tables));
        $this->assertSame(Manager::connection(), $tables['authors_audit'][0]);
        $this->assertSame(Manager::connection('second'), $tables['writers_audit'][0]);

        $this->assertInstanceOf(Checkpoint::class, $manager->seal('authors_audit'));
        $this->assertInstanceOf(Checkpoint::class, $manager->seal('writers_audit'));
        $this->assertTrue($manager->verify('authors_audit')->isValid());
        $this->assertTrue($manager->verify('writers_audit')->isValid());

        $configuration = $this->configuration();
        foreach (['authors_audit' => Manager::connection(), 'writers_audit' => Manager::connection('second')] as $table => $connection) {
            $this->assertSame([$table], $connection->table($configuration->getChainTableName())->pluck('audit_table')->all());
            $this->assertSame([$table], $connection->table($configuration->getCheckpointTableName())->pluck('audit_table')->all());
        }

        Manager::connection('second')->table('writers_audit')->update(['diffs' => '{}']);
        $violations = $manager->verify('writers_audit')->getViolations();
        $this->assertSame([ViolationKind::ModifiedEntry], array_map(static fn (Violation $violation): ViolationKind => $violation->kind, $violations));
        $this->assertTrue($manager->verify('authors_audit')->isValid());
    }

    /**
     * @param class-string<Model> $model
     */
    #[DataProvider('provideChainedTablesOfTheSameNameInTwoStoragesAreRefusedCases')]
    public function testChainedTablesOfTheSameNameInTwoStoragesAreRefused(string $model, string $table): void
    {
        $this->build($model);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(\sprintf('"%s" and "%s" have a chained audit table of the same name, "%s", in two storages', Author::class, $model, $table));

        new IntegrityManager($this->provider)->assertDistinctTableNames();
    }

    /**
     * @return iterable<string, array{class-string<Model>, string}>
     */
    public static function provideChainedTablesOfTheSameNameInTwoStoragesAreRefusedCases(): iterable
    {
        yield 'same name' => [HomonymAuthor::class, 'authors_audit'];

        // the checkpoints and their anchored copy compare the names without case
        yield 'same name but the case' => [CaseAuthor::class, 'Authors_audit'];
    }

    public function testATableOfTheSameNameButTheCaseIsRefusedByTheMethodsThatReadIt(): void
    {
        $this->build(CaseAuthor::class);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('in two storages');

        new IntegrityManager($this->provider)->verify('Authors_audit');
    }

    public function testOnlyTheTableOfTheSameNameIsRefused(): void
    {
        $this->build(HomonymAuthor::class, [Tag::class]);
        $manager = new IntegrityManager($this->provider);

        // listed, so that the commands report it with the others
        $tables = $manager->getChainedTables();
        $this->assertSame(['authors_audit', 'tags_audit'], array_keys($tables));
        $this->assertSame([Author::class, HomonymAuthor::class], $tables['authors_audit'][1]);
        $manager->assertDistinctTableNames('tags_audit');

        try {
            $manager->verify('authors_audit');
            $this->fail('The table of the same name should have been refused.');
        } catch (InvalidArgumentException $invalidArgumentException) {
            $this->assertStringContainsString('in two storages', $invalidArgumentException->getMessage());
        }

        // without its audit tables (the schema update is refused), but not refused
        $this->expectException(QueryException::class);
        $manager->verify('tags_audit');
    }

    public function testTheSchemaUpdateRefusesChainedTablesOfTheSameNameInTwoStorages(): void
    {
        $this->build(HomonymAuthor::class);

        try {
            new SchemaManager($this->provider)->updateAuditSchema();
            $this->fail('The schema update should have been refused.');
        } catch (InvalidArgumentException $invalidArgumentException) {
            $this->assertStringContainsString('in two storages', $invalidArgumentException->getMessage());
        }

        $this->assertFalse(Manager::schema()->hasTable('authors_audit'));
        $this->assertFalse(Manager::schema('second')->hasTable('authors_audit'));
    }

    /**
     * @param class-string<Model>       $model
     * @param list<class-string<Model>> $others more models of the default connection
     */
    private function build(string $model, array $others = []): void
    {
        $capsule = new Manager();
        $capsule->addConnection(['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
        $capsule->addConnection(['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''], 'second');
        $capsule->setAsGlobal();
        $capsule->bootEloquent();

        $dispatcher = new Dispatcher();
        Model::setEventDispatcher($dispatcher);
        foreach (['default', 'second'] as $name) {
            Manager::connection($name)->setEventDispatcher($dispatcher);
        }

        Manager::schema()->create('authors', static function (Blueprint $table): void {
            $table->increments('id');
            $table->string('fullname', 255);
            $table->string('email', 255);
        });
        $table = new $model()->getTable();
        Manager::schema('second')->create($table, static function (Blueprint $table): void {
            $table->increments('id');
            $table->string('name', 255);
        });

        $this->provider = new EloquentProvider($this->createProviderConfiguration([
            'integrity' => true,
            'integrity_signing_key' => KeyPair::generate()->secretKey,
        ]));
        foreach (['default', 'second'] as $name) {
            $this->provider->registerStorageService(new StorageService($name, Manager::connection($name)));
        }

        // one auditing service listens to the models of every connection
        $this->provider->registerAuditingService(new AuditingService('default', Manager::connection()));

        $this->createAuditor()->registerProvider($this->provider);
        $this->configuration()->setStorageMapper(
            static fn (string $class, array $services): StorageService => $services[$model === $class ? 'second' : 'default']
        );
        $this->configuration()->setEntities(array_fill_keys([Author::class, $model, ...$others], ['enabled' => true]));
    }

    private function configuration(): Configuration
    {
        $configuration = $this->provider->getConfiguration();
        $this->assertInstanceOf(Configuration::class, $configuration);

        return $configuration;
    }
}
