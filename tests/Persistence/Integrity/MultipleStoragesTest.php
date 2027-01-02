<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Eloquent\Tests\Persistence\Integrity;

use DH\Auditor\Event\LifecycleEvent;
use DH\Auditor\Exception\InvalidArgumentException;
use DH\Auditor\Integrity\Checkpoint;
use DH\Auditor\Integrity\KeyPair;
use DH\Auditor\Integrity\Violation;
use DH\Auditor\Integrity\ViolationKind;
use DH\Auditor\Provider\Eloquent\Configuration;
use DH\Auditor\Provider\Eloquent\EloquentProvider;
use DH\Auditor\Provider\Eloquent\Persistence\Integrity\IntegrityManager;
use DH\Auditor\Provider\Eloquent\Persistence\Reader\Reader;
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
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Uid\Ulid;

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
        $this->assertSame([ViolationKind::ModifiedEntry], \array_map(static fn (Violation $violation): ViolationKind => $violation->kind, $violations));
        $this->assertTrue($manager->verify('authors_audit')->isValid());
    }

    /**
     * The audit table of a model is created on every storage, but only chained (and its driver checked) on the one
     * that stores the model; a table already chained there is not taken for a table whose "integrity" is off.
     */
    public function testAnAuditTableIsOnlyChainedOnTheStorageOfItsModels(): void
    {
        $this->build(Writer::class);
        new SchemaManager($this->provider)->updateAuditSchema();

        $columns = static fn (string $connection, string $table): bool => Manager::schema($connection)->hasColumn($table, 'hash');
        $this->assertTrue($columns('default', 'authors_audit'));
        $this->assertFalse($columns('second', 'authors_audit'), 'Author is not stored on the second storage.');
        $this->assertTrue($columns('second', 'writers_audit'));
        $this->assertFalse($columns('default', 'writers_audit'), 'Writer is not stored on the default storage.');

        // say, chained there before the storage mapper moved Writer: the update leaves it as it is
        Manager::schema()->table('writers_audit', static function (Blueprint $table): void {
            $table->char('hash', 64)->nullable();
        });
        new SchemaManager($this->provider)->updateAuditSchema();
        $this->assertTrue($columns('default', 'writers_audit'));
        $this->assertFalse(Manager::schema()->hasColumn('writers_audit', 'previous_hash'), 'Not chained by the update either.');
        $this->assertFalse($columns('second', 'authors_audit'));
    }

    /**
     * An entry dispatched by hand while another connection commits (here by a listener of its audit events) is linked
     * in a transaction of its own connection, as at any other time, never in the insert buffer of the other commit:
     * it is kept when that commit fails.
     */
    #[TestWith([0, false])]
    #[TestWith(['auto', false])]
    #[TestWith([0, true])]
    #[TestWith(['auto', true])]
    public function testAnEntryDispatchedByHandWhileAnotherConnectionCommitsIsLinkedApart(int|string $batchSize, bool $commitFails): void
    {
        $this->build(Writer::class, options: ['batch_size' => $batchSize]);
        new SchemaManager($this->provider)->updateAuditSchema();
        $dispatcher = $this->provider->getAuditor()->getEventDispatcher();
        $dispatched = false;
        $authors = 0;
        // dispatched with the second entry of the commit: the first one is in its buffer, the next ones too
        $dispatcher->addListener(LifecycleEvent::class, static function (LifecycleEvent $event) use ($dispatcher, &$dispatched, &$authors, $commitFails): void {
            if (Author::class !== $event->getPayload()['entity'] || 2 !== ++$authors) {
                return;
            }

            $dispatched = true;
            $dispatcher->dispatch(new LifecycleEvent([
                'entity' => Writer::class,
                'table' => 'writers_audit',
                'schema_version' => 2,
                'type' => 'update',
                'object_id' => '1',
                'discriminator' => null,
                'transaction_id' => (string) new Ulid(),
                'diffs' => '{"source":{"id":"1"},"changes":{"name":{"old":null,"new":"Jane Doe"}}}',
                'extra_data' => null,
                'blame_id' => null,
                'blame' => null,
                'created_at' => '2026-12-19 21:00:00.000000',
            ]));
            if ($commitFails) {
                throw new \RuntimeException('Refused.');
            }
        });

        try {
            Manager::connection()->transaction(static function (): void {
                foreach (['John', 'Jane', 'Jim'] as $name) {
                    Author::query()->create(['fullname' => $name.' Doe', 'email' => mb_strtolower($name).'@example.com']);
                }
            });
            $this->assertFalse($commitFails);
        } catch (\RuntimeException $runtimeException) {
            $this->assertTrue($commitFails);
            $this->assertSame('Refused.', $runtimeException->getMessage());
        }

        $this->assertTrue($dispatched);
        $manager = new IntegrityManager($this->provider);
        foreach (['authors_audit' => $commitFails ? 0 : 3, 'writers_audit' => 1] as $table => $entries) {
            $report = $manager->verify($table);
            $this->assertTrue($report->isValid(), $table);
            $this->assertSame($entries, $report->entries, $table);
        }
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

    public function testTheStatusOfATableOfTheSameNameNamesNoOtherEntity(): void
    {
        $this->build(HomonymAuthor::class);

        try {
            new Reader($this->provider)->getIntegrityStatus(Author::class);
            $this->fail('The table of the same name should have been refused.');
        } catch (InvalidArgumentException $invalidArgumentException) {
            // the entity of the other storage may be one the user cannot view
            $this->assertSame(\sprintf('The integrity status of "%s" cannot be read.', Author::class), $invalidArgumentException->getMessage());
            $this->assertStringContainsString(HomonymAuthor::class, (string) $invalidArgumentException->getPrevious()?->getMessage());
        }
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
     * @param list<class-string<Model>> $others  more models of the default connection
     * @param array<string, mixed>      $options more options of the provider
     */
    private function build(string $model, array $others = [], array $options = []): void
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
            ...$options,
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
