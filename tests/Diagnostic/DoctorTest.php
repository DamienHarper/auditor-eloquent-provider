<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Eloquent\Tests\Diagnostic;

use DH\Auditor\Auditor;
use DH\Auditor\Configuration as AuditorConfiguration;
use DH\Auditor\Event\LifecycleEvent;
use DH\Auditor\Provider\AbstractProvider;
use DH\Auditor\Provider\ConfigurationInterface;
use DH\Auditor\Provider\Eloquent\Auditing\NotAuditedReason;
use DH\Auditor\Provider\Eloquent\Configuration;
use DH\Auditor\Provider\Eloquent\Diagnostic\Check;
use DH\Auditor\Provider\Eloquent\Diagnostic\Doctor;
use DH\Auditor\Provider\Eloquent\Diagnostic\Finding;
use DH\Auditor\Provider\Eloquent\Diagnostic\Severity;
use DH\Auditor\Provider\Eloquent\EloquentProvider;
use DH\Auditor\Provider\Eloquent\Persistence\Schema\SchemaManager;
use DH\Auditor\Provider\Eloquent\Service\AuditingService;
use DH\Auditor\Provider\Eloquent\Service\StorageService;
use DH\Auditor\Provider\Eloquent\Tests\Fixtures\Model\Author;
use DH\Auditor\Provider\Eloquent\Tests\Fixtures\Model\Comment;
use DH\Auditor\Provider\Eloquent\Tests\Fixtures\Model\Country;
use DH\Auditor\Provider\Eloquent\Tests\Fixtures\Model\Diagnostic\AbstractDocument;
use DH\Auditor\Provider\Eloquent\Tests\Fixtures\Model\Diagnostic\ChildOfMarkedTag;
use DH\Auditor\Provider\Eloquent\Tests\Fixtures\Model\Diagnostic\ForgottenImport;
use DH\Auditor\Provider\Eloquent\Tests\Fixtures\Model\Diagnostic\MarkedTag;
use DH\Auditor\Provider\Eloquent\Tests\Fixtures\Model\Diagnostic\TaggedPost;
use DH\Auditor\Provider\Eloquent\Tests\Fixtures\Model\Post;
use DH\Auditor\Provider\Eloquent\Tests\Fixtures\Model\PostTagPivot;
use DH\Auditor\Provider\Eloquent\Tests\Fixtures\Model\SharedComment;
use DH\Auditor\Provider\Eloquent\Tests\Fixtures\Model\Tag;
use DH\Auditor\Provider\Eloquent\Tests\Traits\Schema\BlogSchemaSetupTrait;
use Illuminate\Database\Capsule\Manager;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\SQLiteConnection;
use Illuminate\Events\Dispatcher;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\EventDispatcher\EventDispatcher;

/**
 * @internal
 */
#[Small]
final class DoctorTest extends TestCase
{
    use BlogSchemaSetupTrait;

    public function testNothingIsFoundOnAWorkingSetup(): void
    {
        $this->assertSame([], $this->problems());
        $this->assertSame([
            'Auditor',
            'Auditing and storage services',
            'Model events',
            'Audited models (4)',
            'Database connections (default)',
            'Auditing attributes',
            'Audited fields',
            'Many-to-many relations',
            'Audit tables',
        ], \array_map(static fn (Check $check): string => $check->label, new Doctor($this->provider->getAuditor())->examine()));
    }

    public function testNothingIsWritten(): void
    {
        $connection = Manager::connection();
        $connection->enableQueryLog();
        $this->entities([Post::class => [], Country::class => []]);

        $doctor = new Doctor($this->provider->getAuditor(), [TaggedPost::class]);
        $doctor->examine();
        $doctor->report(Post::class);

        $this->assertNotSame([], $connection->getQueryLog());
        foreach ($connection->getQueryLog() as $query) {
            $this->assertMatchesRegularExpression('/^\s*(select|pragma|show)\b/i', $query['query']);
        }
    }

    public function testDisabledAuditor(): void
    {
        $this->provider->getAuditor()->getConfiguration()->disable();

        $this->assertSame(['Error: Auditing is disabled: nothing is audited.'], $this->problems());
    }

    public function testProviderWithAuditingAndStorageDisabled(): void
    {
        $auditor = $this->provider->getAuditor();
        $auditor->registerProvider($this->otherProvider());
        $auditor->disableAuditing($this->provider);
        $auditor->disableStorage($this->provider);

        $this->assertSame([
            'Error: Auditing is disabled for the Eloquent provider: nothing is audited.',
            'Warning: Storage is disabled for the Eloquent provider: the audit tables get no entry.',
        ], $this->problems());
    }

    public function testMissingProvider(): void
    {
        $this->assertSame(['Error: The Eloquent provider is not registered: no model is audited.'], $this->problems(auditor: $this->createAuditor()));
    }

    public function testMissingAuditEventSubscriber(): void
    {
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(LifecycleEvent::class, static fn (LifecycleEvent $event): null => null);
        $auditor = new Auditor(new AuditorConfiguration([]), $dispatcher, false);
        $auditor->registerProvider($this->provider);

        $this->assertSame(['Error: No AuditEventSubscriber listens to LifecycleEvent on the event dispatcher of the auditor: the entries are dispatched and never stored.'], $this->problems(auditor: $auditor));
    }

    public function testMissingServices(): void
    {
        $auditor = $this->createAuditor();
        $auditor->registerProvider(new EloquentProvider(new Configuration([])));

        $doctor = new Doctor($auditor);

        $this->assertSame([
            'Error: No auditing service is registered: no model is audited.',
            'Error: No storage service is registered: the entries cannot be stored.',
        ], $this->messages($doctor->examine()));
        $this->assertFalse($doctor->areModelsLoaded());
    }

    public function testMissingStorageMapper(): void
    {
        $this->provider->registerStorageService(new StorageService('other', $this->otherConnection()));

        $problems = $this->problems();

        $this->assertContains('Error: Several storage services are registered without a storage mapper: the entries cannot be stored.', $problems);
        $this->assertStringStartsWith('Error: The audit tables of '.Author::class.', ', $problems[1]);
    }

    public function testModelsWithoutEventDispatcher(): void
    {
        Model::unsetEventDispatcher();

        $this->assertSame(['Error: The models have no event dispatcher: no change is detected.'], $this->problems());
    }

    public function testMutedModelEvents(): void
    {
        $this->assertSame(['Error: The events of the models are muted: no change is detected.'], Model::withoutEvents(fn (): array => $this->problems()));
        $this->assertSame([], $this->problems());
    }

    public function testReplacedEventDispatcher(): void
    {
        Model::setEventDispatcher(new Dispatcher());

        $this->assertSame(['Error: The auditor does not listen to the event dispatcher of the models: no change is detected.'], $this->problems());
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function testConnectionWhoseTransactionsAreNotHeard(bool $hasDispatcher): void
    {
        $connection = Manager::connection();
        $hasDispatcher ? $connection->setEventDispatcher(new Dispatcher()) : $connection->unsetEventDispatcher();

        $this->assertSame(['Error: The auditor does not hear the transactions of the connection "default": the changes made in a transaction are not audited when it is committed.'], $this->problems());
        $this->assertSame([array_keys($this->provider->getConfiguration()->getEntities())], $this->concernedModels());

        // what the finding says
        $count = Manager::table('authors_audit')->count();
        $connection->transaction(static fn (): bool => Author::query()->firstOrFail()->update(['fullname' => 'Unheard']));
        $this->assertSame($count, Manager::table('authors_audit')->count());
    }

    public function testModelOnAnUnknownConnection(): void
    {
        $model = new class extends Model {
            protected $connection = 'nowhere';

            protected $table = 'authors';
        };
        $this->entities([$model::class => []]);

        $problems = $this->problems();

        $this->assertStringContainsString('is not configured: Database connection [nowhere] not configured.', $problems[0]);
    }

    public function testNoAuditedModel(): void
    {
        $this->entities([]);

        $this->assertSame(['Error: No model is audited.'], $this->problems());
    }

    public function testModelsThatCannotBeLoaded(): void
    {
        $this->entities([AbstractDocument::class => []]);

        $doctor = new Doctor($this->provider->getAuditor());
        $problems = $this->messages($doctor->examine());

        $this->assertCount(1, $problems);
        $this->assertStringStartsWith('Error: The audited models cannot be loaded: Cannot instantiate abstract class', $problems[0]);
        $this->assertFalse($doctor->areModelsLoaded());
    }

    public function testModelsConfiguredByMistake(): void
    {
        $this->entities([
            Author::class => [],
            'App\Models\Gone' => [],
            \stdClass::class => [],
            Tag::class => ['enabled' => false],
            PostTagPivot::class => [],
        ]);

        $this->assertSame([
            'Error: "App\Models\Gone" is configured but the class does not exist.',
            'Error: "stdClass" is configured but is not an Eloquent model.',
            'Info: "'.Tag::class.'" is configured but disabled.',
            'Warning: "'.PostTagPivot::class.'" is a pivot: it has no entry of its own.',
        ], $this->problems());
    }

    public function testModelsOfTheApplicationThatAreNotAudited(): void
    {
        $this->entities([Comment::class => []]);

        $this->assertSame([
            'Warning: "'.SharedComment::class.'" is not audited although its parent "'.Comment::class.'" is marked as auditable.',
            'Warning: "'.ChildOfMarkedTag::class.'" is not audited although its parent "'.MarkedTag::class.'" is marked as auditable.',
            'Info: 2 models are not audited: '.Author::class.', '.Tag::class.'.',
            'Error: "'.MarkedTag::class.'" has an #[Auditable] attribute but is not one of the audited models.',
        ], $this->problems([Comment::class, SharedComment::class, ChildOfMarkedTag::class, Author::class, Tag::class, MarkedTag::class, AbstractDocument::class, PostTagPivot::class]));
    }

    public function testASingleModelOfTheApplicationThatIsNotAudited(): void
    {
        $this->entities([Comment::class => []]);

        $this->assertSame(['Info: 1 model is not audited: '.Author::class.'.'], $this->problems([Author::class]));
        $this->assertSame([[Author::class]], $this->concernedModels([Author::class]));
    }

    public function testManyModelsAreNotAllNamed(): void
    {
        $this->entities([Comment::class => []]);

        $this->assertStringEndsWith(' and 2 more.', $this->problems(array_fill(0, 12, Author::class))[0]);
    }

    public function testAttributesThatAreNotImported(): void
    {
        $this->entities([Comment::class => []]);

        $this->assertContains(
            'Error: "'.ForgottenImport::class.'" has attributes whose class does not exist, which PHP ignores: '.str_replace('ForgottenImport', 'Auditable', ForgottenImport::class).', '.str_replace('ForgottenImport', 'Ignore', ForgottenImport::class).'.',
            $this->problems([ForgottenImport::class]),
        );
    }

    public function testFields(): void
    {
        $this->entities([
            Author::class => ['audited_columns' => ['fullname', 'fullName', 'posts']],
            Tag::class => ['ignored_columns' => ['title']],
            Comment::class => ['ignored_columns' => ['body']],
        ]);

        $this->assertSame([
            'Warning: The "audited_columns" of "'.Author::class.'" are not columns of its table: fullName, posts.',
            'Warning: No column of "'.Tag::class.'" is audited: its updates write no entry.',
        ], $this->problems());
    }

    public function testAnAllowlistOfUnknownColumnsAuditsNothing(): void
    {
        $this->entities([Tag::class => ['audited_columns' => ['name']]]);

        $this->assertSame([
            'Warning: The "audited_columns" of "'.Tag::class.'" are not columns of its table: name.',
            'Warning: No column of "'.Tag::class.'" is audited: its updates write no entry.',
        ], $this->problems());
    }

    public function testRelationsWithoutPivotClass(): void
    {
        $this->entities([TaggedPost::class => ['audited_columns' => ['title']]]);

        $this->assertSame(['Warning: The changes of these many-to-many relations of "'.TaggedPost::class.'" are not audited: almostTags, silentLabels, silentTags.'], $this->problems());

        // an ignored relation is a choice
        $this->entities([TaggedPost::class => ['ignored_columns' => ['almostTags', 'silentTags', 'silentLabels']]]);

        $this->assertSame([], $this->problems());

        // it is still one once auditing is disabled
        $auditor = $this->provider->getAuditor();
        $auditor->getConfiguration()->disable();
        $this->assertSame(['Error: Auditing is disabled: nothing is audited.'], $this->problems());
    }

    public function testMissingAuditTables(): void
    {
        Manager::schema()->drop('tags_audit');
        $this->entities([Tag::class => [], Author::class => ['roots' => ['posts']], Country::class => ['enabled' => false]]);

        $this->assertContains('Error: 2 audit table(s) are missing, the changes that write to them fail: tags_audit, audit_root.', $this->problems());
    }

    public function testAFindingNamesTheModelsItIsAbout(): void
    {
        Manager::schema()->drop('tags_audit');
        Manager::schema()->drop('authors_audit');
        $this->entities([Tag::class => [], Author::class => [], TaggedPost::class => ['audit_table' => 'posts_audit']]);

        $checks = new Doctor($this->provider->getAuditor())->examine();
        $findings = array_values(array_filter(array_merge(...\array_map(static fn (Check $check): array => $check->findings, $checks)), static fn (Finding $finding): bool => Severity::Error === $finding->severity));
        $this->assertCount(1, $findings);
        $this->assertSame([Tag::class, Author::class], $findings[0]->models);
        $this->assertTrue($findings[0]->concerns(Tag::class));
        $this->assertFalse($findings[0]->concerns(TaggedPost::class));
        $this->assertTrue(new Finding(Severity::Error, 'everything')->concerns(TaggedPost::class));
    }

    /**
     * What is known of the other tables is told all the same.
     */
    public function testAnAuditTableThatCannotBeChecked(): void
    {
        Manager::schema()->drop('tags_audit');
        $this->provider->registerStorageService(new StorageService('other', $this->otherConnection()));
        $services = $this->provider->getStorageServices();
        $this->provider->setStorageMapper(static fn (string $entity): mixed => Author::class === $entity ? throw new \RuntimeException('No answer.') : reset($services));
        $this->entities([Author::class => [], Tag::class => []]);

        $this->assertSame([
            'Error: The audit tables of '.Author::class.' cannot be checked: No answer.',
            'Error: 1 audit table(s) are missing, the changes that write to them fail: tags_audit.',
        ], $this->problems());
    }

    public function testMissingIntegrityTables(): void
    {
        $this->entities([Tag::class => ['integrity' => true]]);

        $this->assertSame([
            'Error: 2 audit table(s) are missing, the changes that write to them fail: audit_chain, audit_checkpoint.',
            'Error: 1 audit table(s) miss columns, the changes that write to them fail: tags_audit.',
        ], $this->problems());

        new SchemaManager($this->provider)->updateAuditSchema();

        $this->assertSame([], $this->problems());

        $this->entities([Tag::class => ['integrity' => false]]);

        $this->assertSame(['Warning: 1 audit table(s) are chained while their "integrity" option is off, their new entries will be reported as unchained: tags_audit.'], $this->problems());
    }

    public function testChainedTableOnAnotherConnectionThanTheModel(): void
    {
        $other = $this->otherConnection();
        $provider = new EloquentProvider(new Configuration(['entities' => [Tag::class => ['integrity' => true]]]));
        $provider->registerStorageService(new StorageService('other', $other));
        $provider->registerAuditingService(new AuditingService('default', Manager::connection()));

        $auditor = $this->createAuditor();
        $auditor->registerProvider($provider);
        new SchemaManager($provider)->updateAuditSchema();

        $this->assertSame(['Error: The audit table of "'.Tag::class.'" is chained ("integrity") and stored on another connection than the model: its changes are refused.'], $this->problems(auditor: $auditor));
    }

    public function testLegacyAuditTable(): void
    {
        Manager::schema()->table('tags_audit', static function (Blueprint $table): void {
            $table->dropColumn('schema_version');
        });

        $this->assertSame(['Error: 1 audit table(s) miss columns, the changes that write to them fail: tags_audit.'], $this->problems());
    }

    public function testStorageConnectionWithATablePrefix(): void
    {
        $other = $this->otherConnection('app_');
        $provider = new EloquentProvider(new Configuration(['entities' => [Tag::class => []]]));
        $provider->registerStorageService(new StorageService('other', $other));
        $provider->registerAuditingService(new AuditingService('default', Manager::connection()));

        $auditor = $this->createAuditor();
        $auditor->registerProvider($provider);
        new SchemaManager($provider)->updateAuditSchema();

        $this->assertSame(['Error: The storage connection "other" has a table prefix ("app_"), which the auditor does not support: the changes fail.'], $this->problems(auditor: $auditor));

        // what the finding says
        $this->expectException(\PDOException::class);
        $this->provider->getConfiguration()->setEntities([]);
        Tag::query()->firstOrFail()->update(['title' => 'Prefixed']);
    }

    public function testResolveModel(): void
    {
        $doctor = new Doctor($this->provider->getAuditor(), [TaggedPost::class, 'App\Other\Tag']);

        $this->assertSame([Post::class], $doctor->resolveModel(Post::class));
        $this->assertSame([Post::class], $doctor->resolveModel('\\'.Post::class));
        $this->assertSame([Post::class], $doctor->resolveModel('post'));
        $this->assertSame([TaggedPost::class], $doctor->resolveModel('TaggedPost'));
        $this->assertSame(['App\Other\Tag', Tag::class], $doctor->resolveModel('Tag'));
        // neither configured nor given
        $this->assertSame([Country::class], $doctor->resolveModel(mb_strtolower(Country::class)));
        $this->assertSame([], $doctor->resolveModel(\stdClass::class));
        $this->assertSame([], $doctor->resolveModel('Unknown'));
    }

    public function testReport(): void
    {
        $this->entities([TaggedPost::class => ['ignored_columns' => ['body']], Tag::class => ['enabled' => false]]);
        $doctor = new Doctor($this->provider->getAuditor());

        $report = $doctor->report(TaggedPost::class);

        $this->assertSame(TaggedPost::class, $report->model);
        $this->assertNull($report->reason);
        $this->assertSame('posts_audit', $report->auditTable);
        $this->assertNotNull($report->lastEntry);
        $this->assertSame([
            'id' => null,
            'title' => null,
            'body' => NotAuditedReason::FieldIgnored,
            'created_at' => null,
            'author_id' => null,
            'deleted_at' => null,
        ], $report->fields);
        $this->assertSame(['almostTags' => false, 'silentLabels' => false, 'silentTags' => false, 'tags' => true], $report->relations);

        $this->assertSame(NotAuditedReason::EntityDisabled, $doctor->report(Tag::class)->reason);

        $report = $doctor->report(Country::class);
        $this->assertSame(NotAuditedReason::EntityNotAuditable, $report->reason);
        $this->assertNull($report->auditTable);
        $this->assertNull($report->lastEntry);
        $this->assertSame([], $report->fields);
    }

    public function testReportOfAnIgnoredRelation(): void
    {
        $this->entities([TaggedPost::class => ['ignored_columns' => ['tags']]]);

        $this->assertFalse(new Doctor($this->provider->getAuditor())->report(TaggedPost::class)->relations['tags']);
    }

    public function testReportWithoutAuditTable(): void
    {
        $this->entities([Country::class => [], 'App\Models\Gone' => []]);
        $doctor = new Doctor($this->provider->getAuditor());

        $this->assertNull($doctor->report(Country::class)->lastEntry);
        $this->assertNull($doctor->report('App\Models\Gone')->auditTable);
    }

    /**
     * @param array<string, array<string, mixed>> $entities
     */
    private function entities(array $entities): void
    {
        $this->provider->getConfiguration()->setEntities($entities);
    }

    /**
     * @param list<class-string<Model>> $models
     *
     * @return list<string>
     */
    private function problems(array $models = [], ?Auditor $auditor = null): array
    {
        return $this->messages(new Doctor($auditor ?? $this->provider->getAuditor(), $models)->examine());
    }

    /**
     * @param list<class-string<Model>> $models
     *
     * @return list<list<string>> the models each finding is about
     */
    private function concernedModels(array $models = []): array
    {
        $checks = new Doctor($this->provider->getAuditor(), $models)->examine();

        return \array_map(static fn (Finding $finding): array => $finding->models, array_merge(...\array_map(static fn (Check $check): array => $check->findings, $checks)));
    }

    /**
     * @param list<Check> $checks
     *
     * @return list<string>
     */
    private function messages(array $checks): array
    {
        return \array_map(
            static fn (Finding $finding): string => $finding->severity->name.': '.$finding->message,
            array_merge(...\array_map(static fn (Check $check): array => $check->findings, $checks)),
        );
    }

    private function otherConnection(string $prefix = ''): SQLiteConnection
    {
        return new SQLiteConnection(new \PDO('sqlite::memory:'), '', $prefix, ['name' => 'other']);
    }

    private function otherProvider(): AbstractProvider
    {
        return new class extends AbstractProvider {
            public function getConfiguration(): ConfigurationInterface
            {
                throw new \LogicException('Not used.');
            }

            public function persist(LifecycleEvent $event): void {}

            public function supportsStorage(): bool
            {
                return true;
            }

            public function supportsAuditing(): bool
            {
                return true;
            }
        };
    }
}
