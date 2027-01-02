<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Eloquent\Diagnostic;

use DH\Auditor\Attribute\Auditable;
use DH\Auditor\Auditor;
use DH\Auditor\Event\LifecycleEvent;
use DH\Auditor\EventSubscriber\AuditEventSubscriber;
use DH\Auditor\Provider\Eloquent\Auditing\Integrity\ChainHeads;
use DH\Auditor\Provider\Eloquent\Configuration;
use DH\Auditor\Provider\Eloquent\EloquentProvider;
use DH\Auditor\Provider\Eloquent\Persistence\Schema\SchemaManager;
use DH\Auditor\Provider\Eloquent\Tests\Diagnostic\DoctorTest;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Pivot;
use Illuminate\Events\NullDispatcher;

/**
 * Looks for what prevents changes from being audited, without writing anything to the database.
 *
 * @see DoctorTest
 */
final class Doctor
{
    /**
     * Names given in one finding.
     */
    private const int MAX_NAMES = 10;

    /**
     * Attributes of the core, by short name.
     */
    private const array ATTRIBUTES = ['Auditable', 'AuditRoot', 'DiffLabel', 'Ignore', 'Mask', 'Security'];

    private bool $areModelsLoaded = false;

    /** @var array<string, array<string, bool>> */
    private array $relations = [];

    /**
     * @param list<class-string<Model>> $models models of the application, audited or not: Eloquent has no list of them,
     *                                          and only the audited ones are known from the configuration
     */
    public function __construct(
        private readonly Auditor $auditor,
        private readonly array $models = [],
    ) {}

    /**
     * @return list<Check>
     */
    public function examine(): array
    {
        if (!$this->auditor->hasProvider(EloquentProvider::class)) {
            return [
                $this->checkAuditor(null),
                new Check('Eloquent provider', [new Finding(
                    Severity::Error,
                    'The Eloquent provider is not registered: no model is audited.',
                    'Call Auditor::registerProvider().',
                )]),
            ];
        }

        $provider = $this->provider();
        $checks = [$this->checkAuditor($provider), $this->checkServices($provider)];
        if ([] === $provider->getAuditingServices() || [] === $provider->getStorageServices()) {
            return $checks;
        }

        $checks[] = $this->checkModelEvents($provider);

        try {
            $this->configuration($provider)->getEntities();
        } catch (\Throwable $throwable) {
            // every change fails the same way
            $checks[] = new Check('Audited models', [new Finding(
                Severity::Error,
                \sprintf('The audited models cannot be loaded: %s', $throwable->getMessage()),
                'Check the class names of the "entities" option and the auditing attributes.',
            )]);

            return $checks;
        }

        $this->areModelsLoaded = true;
        $checks[] = $this->checkModels($provider);
        $checks[] = $this->checkConnections($provider);
        $checks[] = $this->checkAttributes($provider);
        $checks[] = $this->checkFields($provider);
        $checks[] = $this->checkRelations($provider);
        $checks[] = $this->checkTables($provider);

        return $checks;
    }

    /**
     * Whether examine() could load the audited models: resolveModel() and report() need them.
     */
    public function areModelsLoaded(): bool
    {
        return $this->areModelsLoaded;
    }

    /**
     * The known models $name stands for: the class of that name, or the ones with that short name.
     *
     * @return list<string>
     */
    public function resolveModel(string $name): array
    {
        $name = mb_ltrim($name, '\\');
        $classes = array_values(array_unique([...$this->models, ...\array_map(\strval(...), array_keys($this->configuration($this->provider())->getEntities()))]));
        if (\in_array($name, $classes, true)) {
            return [$name];
        }

        $found = array_values(array_filter($classes, static fn (string $class): bool => 0 === strcasecmp($class, $name) || str_ends_with(mb_strtolower($class), '\\'.mb_strtolower($name))));

        // a model out of the known ones: it is not audited, which is worth telling
        return [] === $found && is_subclass_of($name, Model::class) ? [new \ReflectionClass($name)->getName()] : $found;
    }

    /**
     * @param string $model a class returned by resolveModel()
     */
    public function report(string $model): ModelReport
    {
        $provider = $this->provider();
        $auditTable = $provider->hasAuditTable($model) ? $this->auditTable($model) : null;

        $lastEntry = null;
        if (null !== $auditTable) {
            try {
                $lastEntry = $provider->getStorageServiceForEntity($model)->getConnection()->table($auditTable)->orderByDesc('id')->value('created_at');
            } catch (\Exception) {
                // no storage mapper, or no table: reported by examine()
            }
        }

        $fields = [];
        $relations = [];
        if (is_subclass_of($model, Model::class) && !new \ReflectionClass($model)->isAbstract()) {
            foreach ($this->columns($model) as $column) {
                $fields[$column] = $provider->getNotAuditedReason($model, $column);
            }

            $relations = $this->auditedRelations($model);
        }

        return new ModelReport($model, $provider->getNotAuditedReason($model), $auditTable, \is_scalar($lastEntry) ? (string) $lastEntry : null, $fields, $relations);
    }

    private function checkAuditor(?EloquentProvider $provider): Check
    {
        $findings = [];
        if (!$this->auditor->getConfiguration()->enabled) {
            $findings[] = new Finding(Severity::Error, 'Auditing is disabled: nothing is audited.', 'Set the "enabled" option of auditor to true for this environment (AUDITOR_ENABLED with auditor-laravel).');
        }

        if ($provider instanceof EloquentProvider && !$this->auditor->isAuditingEnabled($provider)) {
            $findings[] = new Finding(Severity::Error, 'Auditing is disabled for the Eloquent provider: nothing is audited.', 'Remove the call to Auditor::disableAuditing(), or call Auditor::enableAuditing().');
        }

        if ($provider instanceof EloquentProvider && !$this->auditor->isStorageEnabled($provider)) {
            $findings[] = new Finding(Severity::Warning, 'Storage is disabled for the Eloquent provider: the audit tables get no entry.', 'Expected only when another provider stores the entries. Otherwise, remove the call to Auditor::disableStorage().');
        }

        $isSubscribed = array_any(
            $this->auditor->getEventDispatcher()->getListeners(LifecycleEvent::class),
            static fn (mixed $listener): bool => $listener instanceof AuditEventSubscriber || (\is_array($listener) && ($listener[0] ?? null) instanceof AuditEventSubscriber),
        );
        if (!$isSubscribed) {
            $findings[] = new Finding(Severity::Error, 'No AuditEventSubscriber listens to LifecycleEvent on the event dispatcher of the auditor: the entries are dispatched and never stored.', 'Give the Auditor the dispatcher the subscriber is attached to, or let it attach the subscriber (third argument of its constructor).');
        }

        return new Check('Auditor', $findings);
    }

    private function checkServices(EloquentProvider $provider): Check
    {
        $findings = [];
        if ([] === $provider->getAuditingServices()) {
            $findings[] = new Finding(Severity::Error, 'No auditing service is registered: no model is audited.', 'Call EloquentProvider::registerAuditingService().');
        }

        if ([] === $provider->getStorageServices()) {
            $findings[] = new Finding(Severity::Error, 'No storage service is registered: the entries cannot be stored.', 'Call EloquentProvider::registerStorageService().');
        }

        if ($provider->isStorageMapperRequired() && null === $this->configuration($provider)->getStorageMapper()) {
            $findings[] = new Finding(Severity::Error, 'Several storage services are registered without a storage mapper: the entries cannot be stored.', 'Set the "storage_mapper" option.');
        }

        return new Check('Auditing and storage services', $findings);
    }

    /**
     * The changes are detected through the events of the models.
     */
    private function checkModelEvents(EloquentProvider $provider): Check
    {
        $dispatcher = Model::getEventDispatcher();
        $findings = match (true) {
            null === $dispatcher => [new Finding(Severity::Error, 'The models have no event dispatcher: no change is detected.', 'Remove the call to Model::unsetEventDispatcher().')],
            $dispatcher instanceof NullDispatcher => [new Finding(Severity::Error, 'The events of the models are muted: no change is detected.', 'Look for Model::withoutEvents(), or for the WithoutModelEvents trait of a seeder.')],
            !$provider->isListeningTo($dispatcher) => [new Finding(Severity::Error, 'The auditor does not listen to the event dispatcher of the models: no change is detected.', 'The dispatcher was replaced after the provider was built (Model::setEventDispatcher(), or Event::fake() in a test): register the auditing service after it.')],
            default => [],
        };

        return new Check('Model events', $findings);
    }

    /**
     * The changes of a transaction are written when its connection announces the commit.
     */
    private function checkConnections(EloquentProvider $provider): Check
    {
        $connections = [];
        $models = [];
        $findings = [];
        foreach ($this->auditedModels($provider) as $model) {
            try {
                $connection = new $model()->getConnection();
            } catch (\Throwable $throwable) {
                $findings[] = new Finding(Severity::Error, \sprintf('The connection of "%s" is not configured: %s', $model, $throwable->getMessage()), null, [$model]);

                continue;
            }

            $connections[(string) $connection->getName()] = $connection;
            $models[(string) $connection->getName()][] = $model;
        }

        foreach ($connections as $name => $connection) {
            // without model events, the dispatcher to compare with is not known: reported by checkModelEvents()
            if (!$provider->isListeningTo($connection->getEventDispatcher()) && $provider->isListeningTo(Model::getEventDispatcher())) {
                $findings[] = new Finding(
                    Severity::Error,
                    \sprintf('The auditor does not hear the transactions of the connection "%s": the changes made in a transaction are not audited when it is committed.', $name),
                    'Give the connection the event dispatcher of the models (Connection::setEventDispatcher()), and look for DB::unsetEventDispatcher().',
                    $models[$name],
                );
            }
        }

        ksort($connections);

        return new Check([] === $connections ? 'Database connections' : \sprintf('Database connections (%s)', implode(', ', array_keys($connections))), $findings);
    }

    private function checkModels(EloquentProvider $provider): Check
    {
        $entities = $this->configuration($provider)->getEntities();
        $findings = [] === $entities ? [new Finding(Severity::Error, 'No model is audited.', 'List the models in the "entities" option (auditor-laravel finds the ones marked #[Auditable] in the "discover" directories).')] : [];
        $audited = [];
        foreach ($entities as $model => $options) {
            $model = (string) $model;
            if (!isset($options['computed_audit_table_name'])) {
                $findings[] = new Finding(Severity::Error, \sprintf('"%s" is configured but %s.', $model, class_exists($model) ? 'is not an Eloquent model' : 'the class does not exist'), 'Fix the class name in the "entities" option.', [$model]);
            } elseif (!($options['enabled'] ?? true)) {
                $findings[] = new Finding(Severity::Info, \sprintf('"%s" is configured but disabled.', $model), null, [$model]);
            } elseif (is_subclass_of($model, Pivot::class)) {
                $findings[] = new Finding(Severity::Warning, \sprintf('"%s" is a pivot: it has no entry of its own.', $model), 'attach() and detach() are recorded in the history of the audited model they are called on; the updates of the other columns of the pivot are not. To audit them, make it a model (extend Model) with its own relations.', [$model]);
            } else {
                $audited[$model] = true;
            }
        }

        $others = [];
        foreach ($this->otherModels($entities) as $model) {
            if ($this->declaresAuditable($model)) {
                // reported with the attributes
                continue;
            }

            $parent = array_find(array_values(class_parents($model)), fn (string $parent): bool => isset($audited[$parent]) || $this->declaresAuditable($parent));
            if (null !== $parent) {
                $findings[] = new Finding(Severity::Warning, \sprintf('"%s" is not audited although its parent "%s" is marked as auditable.', $model, $parent), 'Neither #[Auditable] nor the "entities" option applies to subclasses: declare each class.', [$model]);
            } elseif (!is_subclass_of($model, Pivot::class)) {
                $others[] = $model;
            }
        }

        if ([] !== $others) {
            $findings[] = new Finding(Severity::Info, \sprintf('%d %s not audited: %s.', \count($others), 1 === \count($others) ? 'model is' : 'models are', $this->names($others)), null, $others);
        }

        return new Check(\sprintf('Audited models (%d)', \count($audited)), $findings);
    }

    private function checkAttributes(EloquentProvider $provider): Check
    {
        $findings = [];
        $entities = $this->configuration($provider)->getEntities();
        foreach ($this->otherModels($entities) as $model) {
            if ($this->declaresAuditable($model)) {
                $findings[] = new Finding(Severity::Error, \sprintf('"%s" has an #[Auditable] attribute but is not one of the audited models.', $model), 'The provider reads the attributes of the models it is given: list the class in the "entities" option. With auditor-laravel, add its directory to "discover", or run auditor:clear when the discovered models are cached.', [$model]);
            }
        }

        foreach (array_unique([...$this->models, ...\array_map(\strval(...), array_keys($entities))]) as $model) {
            $ignored = class_exists($model) ? $this->unknownAttributes($model) : [];
            if ([] !== $ignored) {
                $findings[] = new Finding(
                    Severity::Error,
                    \sprintf('"%s" has attributes whose class does not exist, which PHP ignores: %s.', $model, implode(', ', $ignored)),
                    'Import the attributes of the core (use '.Auditable::class.';): until then the model is not audited, its ignored or masked fields are, or everybody can read its entries.',
                    [$model],
                );
            }
        }

        return new Check('Auditing attributes', $findings);
    }

    private function checkFields(EloquentProvider $provider): Check
    {
        $findings = [];
        $configuration = $this->configuration($provider);
        foreach ($this->auditedModels($provider) as $model) {
            $columns = $this->columns($model);
            if ([] === $columns) {
                // no table yet, or a connection that fails: every query of the model does too
                continue;
            }

            $options = $configuration->getEntities()[$model];
            $auditedColumns = $options['audited_columns'] ?? null;
            if (\is_array($auditedColumns)) {
                $unknown = array_diff(array_filter($auditedColumns, \is_string(...)), $columns);
                if ([] !== $unknown) {
                    $findings[] = new Finding(Severity::Warning, \sprintf('The "audited_columns" of "%s" are not columns of its table: %s.', $model, $this->names($unknown)), 'Use the names of the columns, not the ones of accessors nor relations.', [$model]);
                }
            }

            $ignored = $options['ignored_columns'] ?? [];
            $ignored = [...$configuration->getIgnoredColumns(), ...(\is_array($ignored) ? $ignored : [])];
            $fields = array_diff($columns, [new $model()->getKeyName()]);
            $audited = array_filter($fields, static fn (string $field): bool => !\in_array($field, $ignored, true) && (!\is_array($auditedColumns) || \in_array($field, $auditedColumns, true)));
            if ([] !== $fields && [] === $audited) {
                $findings[] = new Finding(Severity::Warning, \sprintf('No column of "%s" is audited: its updates write no entry.', $model), 'Review "ignored_columns", "audited_columns" and the #[Ignore] attributes.', [$model]);
            }
        }

        return new Check('Audited fields', $findings);
    }

    private function checkRelations(EloquentProvider $provider): Check
    {
        $findings = [];
        foreach ($this->auditedModels($provider) as $model) {
            $silent = array_keys(array_filter($this->relations($model), fn (bool $hasPivot, string $relation): bool => !$hasPivot && !$this->isRelationIgnored($model, $relation), ARRAY_FILTER_USE_BOTH));
            if ([] !== $silent) {
                $findings[] = new Finding(Severity::Warning, \sprintf('The changes of these many-to-many relations of "%s" are not audited: %s.', $model, $this->names($silent)), 'attach(), detach() and sync() fire no event without a pivot class: add ->using(YourPivot::class), a class that extends Pivot (MorphPivot for a polymorphic relation).', [$model]);
            }
        }

        return new Check('Many-to-many relations', $findings);
    }

    private function checkTables(EloquentProvider $provider): Check
    {
        $schemaManager = new SchemaManager($provider);
        $configuration = $this->configuration($provider);
        $advice = 'Call SchemaManager::updateAuditSchema() (audit:schema:update with auditor-laravel).';
        $findings = [];
        $missing = [];
        $outdated = [];
        $unchained = [];
        $prefixed = [];
        $unreadable = [];

        foreach ($configuration->getEntities() as $model => $options) {
            $model = (string) $model;
            $auditTable = $this->auditTable($model);
            // nothing is written to the table of a disabled model
            if (null === $auditTable || !($options['enabled'] ?? true) || is_subclass_of($model, Pivot::class)) {
                continue;
            }

            try {
                $connection = $provider->getStorageServiceForEntity($model)->getConnection();
                $schema = $connection->getSchemaBuilder();
                if ('' !== $connection->getTablePrefix()) {
                    $prefixed[(string) $connection->getName()][$connection->getTablePrefix()][] = $model;
                }

                $isChained = $configuration->isChainedAuditTable($auditTable);
                if ($isChained) {
                    ChainHeads::assertSupportedConnection($connection);
                    if ($connection->getName() !== $this->connectionName($model)) {
                        $findings[] = new Finding(Severity::Error, \sprintf('The audit table of "%s" is chained ("integrity") and stored on another connection than the model: its changes are refused.', $model), 'Store the audit table on the connection of the model, or turn its "integrity" option off.', [$model]);
                    }
                }

                $columns = $this->columnsOf($connection, $auditTable);
                if ([] === $columns) {
                    $missing[$auditTable][$model] = true;
                } elseif ([] !== $schemaManager->missingColumns($columns, $isChained)) {
                    $outdated[$auditTable][$model] = true;
                } elseif ($schemaManager->isUnchained($auditTable, $columns)) {
                    $unchained[$auditTable][$model] = true;
                }

                $tables = [
                    ...($configuration->hasRoots($model) ? [$configuration->getRootIndexTableName()] : []),
                    ...($isChained ? [$configuration->getChainTableName(), $configuration->getCheckpointTableName()] : []),
                ];
                foreach ($tables as $table) {
                    if (!$schema->hasTable($table)) {
                        $missing[$table][$model] = true;
                    }
                }
            } catch (\Throwable $throwable) {
                // often the same for every model: the storage connection does not answer
                $unreadable[$throwable->getMessage()][] = $model;
            }
        }

        foreach ($unreadable as $error => $models) {
            $findings[] = new Finding(Severity::Error, \sprintf('The audit tables of %s cannot be checked: %s', $this->names($models), $error), 'Check the connection of the storage services and the "storage_mapper".', $models);
        }

        if ([] !== $missing) {
            $findings[] = new Finding(Severity::Error, \sprintf('%d audit table(s) are missing, the changes that write to them fail: %s.', \count($missing), $this->names(array_keys($missing))), $advice, $this->models($missing));
        }

        if ([] !== $outdated) {
            $findings[] = new Finding(Severity::Error, \sprintf('%d audit table(s) miss columns, the changes that write to them fail: %s.', \count($outdated), $this->names(array_keys($outdated))), $advice, $this->models($outdated));
        }

        if ([] !== $unchained) {
            $findings[] = new Finding(Severity::Warning, \sprintf('%d audit table(s) are chained while their "integrity" option is off, their new entries will be reported as unchained: %s.', \count($unchained), $this->names(array_keys($unchained))), 'Turn the "integrity" option on again, or stop chaining the table (see the documentation of the integrity).', $this->models($unchained));
        }

        foreach ($prefixed as $name => $prefixes) {
            foreach ($prefixes as $prefix => $models) {
                $findings[] = new Finding(Severity::Error, \sprintf('The storage connection "%s" has a table prefix ("%s"), which the auditor does not support: the changes fail.', $name, $prefix), 'Store the audit tables on a connection without "prefix", and use the "table_prefix" option.', $models);
            }
        }

        return new Check('Audit tables', $findings);
    }

    /**
     * The models that write to these tables.
     *
     * @param array<string, array<string, true>> $tables
     *
     * @return list<string>
     */
    private function models(array $tables): array
    {
        return array_keys(array_merge(...array_values($tables)));
    }

    /**
     * The audited models: enabled, and not a pivot, which has no entry of its own.
     *
     * @return list<class-string<Model>>
     */
    private function auditedModels(EloquentProvider $provider): array
    {
        $models = [];
        foreach ($this->configuration($provider)->getEntities() as $model => $options) {
            if (($options['enabled'] ?? true) && isset($options['computed_audit_table_name']) && is_subclass_of($model, Model::class) && !is_subclass_of($model, Pivot::class)) {
                $models[] = $model;
            }
        }

        return $models;
    }

    /**
     * The known models that are not configured, abstract classes left out.
     *
     * @param array<mixed> $entities
     *
     * @return list<class-string<Model>>
     */
    private function otherModels(array $entities): array
    {
        return array_values(array_filter($this->models, static fn (string $model): bool => !isset($entities[$model]) && !new \ReflectionClass($model)->isAbstract()));
    }

    /**
     * @param class-string $class
     */
    private function declaresAuditable(string $class): bool
    {
        return [] !== new \ReflectionClass($class)->getAttributes(Auditable::class, \ReflectionAttribute::IS_INSTANCEOF);
    }

    /**
     * Attributes named as the ones of the core, whose class does not exist: a missing import, mostly.
     *
     * @param class-string $class
     *
     * @return list<string>
     */
    private function unknownAttributes(string $class): array
    {
        $names = [];
        $reflection = new \ReflectionClass($class);
        foreach ([$reflection, ...$reflection->getProperties()] as $element) {
            foreach ($element->getAttributes() as $attribute) {
                $name = $attribute->getName();
                if (\in_array(class_basename($name), self::ATTRIBUTES, true) && !class_exists($name)) {
                    $names[$name] = true;
                }
            }
        }

        return array_keys($names);
    }

    /**
     * @param class-string<Model> $model
     *
     * @return array<string, bool>
     */
    private function relations(string $model): array
    {
        return $this->relations[$model] ??= new PivotRelations()->of($model);
    }

    /**
     * @param class-string<Model> $model
     *
     * @return array<string, bool>
     */
    private function auditedRelations(string $model): array
    {
        $relations = $this->relations($model);
        foreach (array_keys($relations) as $relation) {
            $relations[$relation] = $relations[$relation] && !$this->isRelationIgnored($model, $relation);
        }

        return $relations;
    }

    /**
     * A relation is ignored as a column is, but "audited_columns" does not apply to it.
     */
    private function isRelationIgnored(string $model, string $relation): bool
    {
        // read from the configuration: when auditing is disabled, it is the reason given for every field
        $configuration = $this->configuration($this->provider());
        $ignored = $configuration->getEntities()[$model]['ignored_columns'] ?? [];

        return \in_array($relation, [...$configuration->getIgnoredColumns(), ...(\is_array($ignored) ? $ignored : [])], true);
    }

    /**
     * The columns of the table of a model, none when they cannot be read.
     *
     * @param class-string<Model> $model
     *
     * @return list<string>
     */
    private function columns(string $model): array
    {
        try {
            $instance = new $model();

            return $this->columnsOf($instance->getConnection(), $instance->getTable());
        } catch (\Throwable) {
            return [];
        }
    }

    /**
     * @return list<string> none when the table does not exist
     */
    private function columnsOf(Connection $connection, string $table): array
    {
        return array_values(array_filter($connection->getSchemaBuilder()->getColumnListing($table), \is_string(...)));
    }

    private function connectionName(string $model): ?string
    {
        return is_subclass_of($model, Model::class) ? new $model()->getConnection()->getName() : null;
    }

    private function auditTable(string $model): ?string
    {
        $auditTable = $this->configuration($this->provider())->getEntities()[$model]['computed_audit_table_name'] ?? null;

        return \is_string($auditTable) ? $auditTable : null;
    }

    /**
     * @param array<string> $names
     */
    private function names(array $names): string
    {
        $names = array_values($names);
        $others = \count($names) - self::MAX_NAMES;

        return implode(', ', \array_slice($names, 0, self::MAX_NAMES)).(0 < $others ? \sprintf(' and %d more', $others) : '');
    }

    private function provider(): EloquentProvider
    {
        $provider = $this->auditor->getProvider(EloquentProvider::class);
        \assert($provider instanceof EloquentProvider);   // helps PHPStan

        return $provider;
    }

    private function configuration(EloquentProvider $provider): Configuration
    {
        $configuration = $provider->getConfiguration();
        \assert($configuration instanceof Configuration);   // helps PHPStan

        return $configuration;
    }
}
