<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Eloquent\Persistence\Revert;

use DH\Auditor\Blame\BlameContext;
use DH\Auditor\Exception\InvalidArgumentException;
use DH\Auditor\Exception\RevertException;
use DH\Auditor\History\BlameOrigin;
use DH\Auditor\Model\Entry;
use DH\Auditor\Model\TransactionType;
use DH\Auditor\Provider\Eloquent\Configuration;
use DH\Auditor\Provider\Eloquent\EloquentProvider;
use DH\Auditor\Provider\Eloquent\Persistence\Reader\Filter\JsonFilter;
use DH\Auditor\Provider\Eloquent\Persistence\Reader\Filter\TransactionIdFilter;
use DH\Auditor\Provider\Eloquent\Tests\Persistence\Revert\ReverterTest;
use DH\Auditor\Revert\ConflictStrategy;
use DH\Auditor\Revert\Field;
use DH\Auditor\Revert\Obstacle;
use DH\Auditor\Revert\ObstacleKind;
use DH\Auditor\Revert\OperationKind;
use DH\Auditor\Revert\OperationSorter;
use DH\Auditor\Revert\Reference;
use DH\Auditor\Revert\ReverterInterface;
use DH\Auditor\Revert\RevertOperation;
use DH\Auditor\Revert\RevertPlan;
use DH\Auditor\Revert\RevertPlanner;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder;
use Illuminate\Events\NullDispatcher;

/**
 * Reverts whole actions: the models a transaction created are deleted, the ones it deleted are created again with
 * their key, the columns and the many-to-many links it changed are put back.
 *
 * The changes go through Eloquent, on models of their own, so that they are audited and that the observers of the
 * application run: refresh the models already loaded after a revert.
 *
 * @see ReverterTest
 */
final readonly class Reverter implements ReverterInterface
{
    public function __construct(private EloquentProvider $provider) {}

    public function plan(array|string $transactionIds, ConflictStrategy $strategy = ConflictStrategy::Refuse): RevertPlan
    {
        $transactionIds = self::ids($transactionIds);
        $read = $this->read($transactionIds);
        $entries = array_merge(...array_values($read));

        return $this->prepare($this->store($entries, $this->connection($entries), false), $read, $transactionIds, $strategy);
    }

    public function revert(array|string $transactionIds, ConflictStrategy $strategy = ConflictStrategy::Refuse, ?string $fingerprint = null): RevertPlan
    {
        $transactionIds = self::ids($transactionIds);
        $read = $this->read($transactionIds);
        $entries = array_merge(...array_values($read));
        $connection = $this->connection($entries);
        $stack = $this->provider->getAuditor()->getConfiguration()->getBlameContextStack();
        $object = self::source($entries[0]) ?? new Reference((string) $entries[0]->entity, $entries[0]->objectId);

        $write = function () use ($connection, $read, $entries, $transactionIds, $strategy, $fingerprint, &$object): RevertPlan {
            $store = $this->store($entries, $connection, true);
            self::lock($store, $entries);
            $plan = $this->prepare($store, $read, $transactionIds, $strategy);
            if ([] !== $plan->obstacles || (null !== $fingerprint && !hash_equals($plan->fingerprint(), $fingerprint))) {
                throw new RevertException($plan);
            }

            $removed = \count($this->provider->getCurrentTransaction($connection)?->getRemoved() ?? []);
            foreach ($plan->operations as $operation) {
                $object = $operation->object;

                try {
                    $isWritten = $this->write($store, $operation);
                } catch (\PDOException $pdoException) {
                    throw $pdoException;
                } catch (\Exception $exception) {
                    throw self::rejected($transactionIds, $object, 'a listener of the application refused the change: '.$exception->getMessage(), $exception);
                }

                if (!$isWritten) {
                    throw self::rejected($transactionIds, $object, 'a listener of the application refused the change');
                }
            }

            $this->checkRemoved($connection, $plan, $removed);

            return $plan;
        };

        try {
            // the entries are written at the commit, in the blame context of the first change
            return $stack->run(BlameContext::revert($transactionIds, $stack->current()), static fn (): RevertPlan => $connection->transaction($write));
        } catch (\PDOException $pdoException) {
            // an unique value taken since, a row of a table without model…
            if (!str_starts_with((string) $pdoException->getCode(), '23')) {
                throw $pdoException;
            }

            throw self::rejected($transactionIds, $object, 'the database refused the change: '.($pdoException->getPrevious() ?? $pdoException)->getMessage(), $pdoException);
        }
    }

    public function findAgentRun(string $run): array
    {
        $transactionIds = [];
        foreach ($this->auditTables() as $class) {
            $query = RevertStore::query($this->provider, $class)->addFilter(new JsonFilter('blame', 'via.data.run', $run, '=', true));
            foreach ($query->execute() as $entry) {
                if (BlameOrigin::Agent === BlameOrigin::fromEntry($entry) && null !== $entry->transactionId) {
                    $transactionIds[$entry->transactionId] ??= $entry->getSortKey();
                }
            }
        }

        asort($transactionIds, SORT_STRING);

        return array_map(strval(...), array_keys($transactionIds));
    }

    /**
     * All the entries of the transactions, whatever the roles and the read scope of the current user: an interface that
     * lets a user revert an action checks that they can read all of it.
     *
     * @param list<string> $transactionIds
     *
     * @return list<Entry>
     */
    public function getEntries(array $transactionIds): array
    {
        return array_merge(...array_values($this->read($transactionIds)));
    }

    /**
     * The entries of the transactions, by a class of the audit table they were read from.
     *
     * @param list<string> $transactionIds
     *
     * @return array<string, list<Entry>>
     */
    private function read(array $transactionIds): array
    {
        $entries = [];
        foreach ($this->auditTables() as $class) {
            $entries[$class] = [];
            foreach ($transactionIds as $transactionId) {
                $query = RevertStore::query($this->provider, $class)->addFilter(new TransactionIdFilter($transactionId));
                array_push($entries[$class], ...$query->execute());
            }
        }

        return $entries;
    }

    /**
     * A model of each audit table.
     *
     * @return list<string>
     */
    private function auditTables(): array
    {
        $configuration = $this->provider->getConfiguration();
        \assert($configuration instanceof Configuration);
        $classes = [];
        foreach (array_keys($configuration->getEntities()) as $class) {
            $class = (string) $class;
            if ($this->provider->hasAuditTable($class)) {
                $query = RevertStore::query($this->provider, $class);
                $classes[spl_object_id($query->getConnection()).'.'.$query->getTable()] ??= $class;
            }
        }

        return array_values($classes);
    }

    /**
     * @param list<string>|string $transactionIds
     *
     * @return non-empty-list<string>
     */
    private static function ids(array|string $transactionIds): array
    {
        $transactionIds = array_values(array_unique((array) $transactionIds));
        if ([] === $transactionIds || \in_array('', $transactionIds, true)) {
            throw new InvalidArgumentException('Give the id of the transaction to revert.');
        }

        return $transactionIds;
    }

    private static function source(Entry $entry): ?Reference
    {
        $class = $entry->getDiffSource()['class'] ?? null;

        return \is_string($class) ? new Reference($class, $entry->objectId) : null;
    }

    /**
     * The connection of the models of the entries.
     *
     * @param list<Entry> $entries
     *
     * @phpstan-assert non-empty-list<Entry> $entries
     */
    private function connection(array $entries): Connection
    {
        if ([] === $entries) {
            throw new InvalidArgumentException('There is no audit entry for this transaction.');
        }

        $connections = [];
        foreach ($entries as $entry) {
            $class = self::source($entry)?->class;
            if (null !== $class && is_subclass_of($class, Model::class)) {
                $connection = new $class()->getConnection();
                $connections[spl_object_id($connection)] = $connection;
            }
        }

        if (1 !== \count($connections)) {
            throw new InvalidArgumentException([] === $connections
                ? 'The audit entries of this transaction name no model, or have the format of an older version: they cannot be reverted.'
                : 'The models of these transactions belong to several connections: revert them one transaction at a time.');
        }

        return reset($connections);
    }

    /**
     * @param list<Entry> $entries
     */
    private function store(array $entries, Connection $connection, bool $lock): RevertStore
    {
        $objects = [];
        foreach ($entries as $entry) {
            $objects[(string) self::source($entry)] = true;
        }

        $store = new RevertStore($this->provider, $connection, $objects, $lock);
        foreach ($entries as $entry) {
            $object = self::source($entry);
            if ($object instanceof Reference) {
                $store->keepDocuments($object, [$entry]);
            }
        }

        return $store;
    }

    /**
     * Reads the models of the entries with their rows locked, always in the same order, before anything else is read:
     * with the isolation level of MySQL (REPEATABLE READ), the first plain SELECT of a transaction sets what the next
     * ones see, and would hide what another transaction commits while a lock is waited for.
     *
     * @param list<Entry> $entries
     */
    private static function lock(RevertStore $store, array $entries): void
    {
        $objects = [];
        foreach ($entries as $entry) {
            $object = self::source($entry);
            if ($object instanceof Reference) {
                $objects[(string) $object] = $object;
            }
        }

        ksort($objects, SORT_STRING);
        array_walk($objects, $store->find(...));
    }

    /**
     * The plan, its operations in the order they are written, with the obstacles that the database tells.
     *
     * @param array<string, list<Entry>> $read           by a class of their audit table
     * @param non-empty-list<string>     $transactionIds
     */
    private function prepare(RevertStore $store, array $read, array $transactionIds, ConflictStrategy $strategy): RevertPlan
    {
        $altered = $store->altered($read);
        if ([] !== $altered) {
            // nothing they tell can be trusted, not even the object
            return new RevertPlan($transactionIds, [], $altered);
        }

        $entries = array_merge(...array_values($read));
        $obstacles = $this->notAudited($entries);
        if ([] !== $obstacles) {
            return new RevertPlan($transactionIds, [], $obstacles);
        }

        $plan = new RevertPlanner($store)->plan($entries, $transactionIds, $strategy);
        // the planner read the history of the deleted objects
        $plan = $plan->with($store->altered([]));

        $notices = [];

        /** @var array<string, list<RevertOperation>> $operations */
        $operations = array_fill_keys(array_column(OperationKind::cases(), 'value'), []);
        foreach ($plan->operations as $operation) {
            $operations[$operation->kind->value][] = OperationKind::Create === $operation->kind ? self::withoutDefaults($store, self::withoutGenerated($store, $operation), $plan, $notices) : $operation;
        }

        array_push($operations['unlink'], ...$this->unlinkDeleted($store, $entries, $operations['delete']));

        $sorter = new OperationSorter($store);
        [$deletions, $emptied] = $sorter->deletions($operations['delete']);
        [$creations, $completed] = $sorter->creations($operations['create']);
        [$firstDeletions, $deletions] = self::partition($deletions, self::previousReferences([...$operations['restore'], ...$operations['update']]));
        $created = array_fill_keys(array_map(static fn (RevertOperation $operation): string => (string) $operation->object, $operations['create']), true);
        $isIndependent = static fn (RevertOperation $operation): bool => array_all($operation->values, static fn (mixed $value): bool => !$value instanceof Reference || !isset($created[(string) $value]));
        $plan = new RevertPlan($plan->transactionIds, [
            ...$operations['unlink'],
            ...$emptied,
            // what can go first leaves its unique values to the models created again
            ...$firstDeletions,
            ...array_filter($operations['update'], $isIndependent),
            ...$creations,
            ...$completed,
            ...$operations['restore'],
            ...array_filter($operations['update'], static fn (RevertOperation $operation): bool => !$isIndependent($operation)),
            ...$operations['link'],
            ...$deletions,
        ], $plan->obstacles, $plan->notices);

        foreach ($plan->operations as $operation) {
            match ($operation->kind) {
                OperationKind::Create => $this->checkCreated($store, $operation, $plan, $obstacles, $notices),
                OperationKind::Link => $this->checkLinked($store, $operation, $notices),
                default => null,
            };

            foreach ($store->uncertainDocuments($operation) as $name) {
                $notices[] = new Obstacle(ObstacleKind::UnknownState, $operation->object, \sprintf('%s (%s): its audit entries write an empty list and an empty object the same way, it holds an empty list.', $operation->object, $name), $name);
            }
        }

        $this->checkReferrers($store, $plan, $obstacles);

        return $plan->with($obstacles, $notices);
    }

    /**
     * The links that the action made with the models to delete: Eloquent does not remove them with the model.
     *
     * @param list<Entry>           $entries
     * @param list<RevertOperation> $deletions
     *
     * @return list<RevertOperation>
     */
    private function unlinkDeleted(RevertStore $store, array $entries, array $deletions): array
    {
        $deleted = [];
        $isKept = [];
        foreach ($deletions as $deletion) {
            $key = (string) $deletion->object;
            $deleted[$key] = $deletion;
            $isKept[$key] = null !== $store->softDeleteField($deletion->object->class);
        }

        $operations = [];
        foreach ($entries as $entry) {
            $source = (string) self::source($entry);
            $deletion = $deleted[$source] ?? null;
            $target = Reference::fromSummary($entry->getDiffTarget());
            $field = $entry->getDiffSource()['field'] ?? null;
            if (null !== $deletion && TransactionType::Associate->value === $entry->type && $target instanceof Reference && \is_string($field)
                // a soft deleted model keeps its links with the ones that stay
                && !($isKept[$source] && ($isKept[(string) $target] ?? true))
                && $store->countLinks($deletion->object, $field, $target) > 0
            ) {
                $operations[$deletion->object.'.'.$field.'.'.$target] = new RevertOperation(OperationKind::Unlink, $deletion->object, $deletion->label, field: $field, target: $target);
            }
        }

        return array_values($operations);
    }

    /**
     * The deletions of models that no other operation has to leave first, then the other ones.
     *
     * @param list<RevertOperation> $deletions  a model comes before the ones it refers to
     * @param array<string, true>   $referenced objects that the rows refer to until they are updated
     *
     * @return array{list<RevertOperation>, list<RevertOperation>}
     */
    private static function partition(array $deletions, array $referenced): array
    {
        $first = [];
        $last = [];
        foreach ($deletions as $deletion) {
            if (isset($referenced[(string) $deletion->object])) {
                $last[] = $deletion;
                $referenced += self::previousReferences([$deletion]);
            } else {
                $first[] = $deletion;
            }
        }

        return [$first, $last];
    }

    /**
     * @param list<RevertOperation> $operations
     *
     * @return array<string, true>
     */
    private static function previousReferences(array $operations): array
    {
        $references = [];
        foreach ($operations as $operation) {
            foreach ($operation->previous as $value) {
                if ($value instanceof Reference) {
                    $references[(string) $value] = true;
                }
            }
        }

        return $references;
    }

    /**
     * The objects whose class is not a model any more (renamed, removed), or not an audited one (disabled, or whose entries are read
     * with the ones of another model of their table): they would be left out, or reverted without an entry.
     *
     * @param list<Entry> $entries
     *
     * @return list<Obstacle>
     */
    private function notAudited(array $entries): array
    {
        $obstacles = [];
        foreach ($entries as $entry) {
            $object = self::source($entry);
            if ($object instanceof Reference && !$this->provider->isAudited($object->class)) {
                $obstacles[(string) $object] = new Obstacle(ObstacleKind::Unsupported, $object, \sprintf('%s: its class is not an audited model any more.', $object));
            }
        }

        return array_values($obstacles);
    }

    /**
     * The values of the generated columns, which a snapshot holds, are written by the database.
     */
    private static function withoutGenerated(RevertStore $store, RevertOperation $operation): RevertOperation
    {
        $columns = $store->columns($operation->object->class);

        return new RevertOperation($operation->kind, $operation->object, $operation->label, array_filter(
            $operation->values,
            static fn (string $name): bool => !($columns[$name]['isGenerated'] ?? false),
            ARRAY_FILTER_USE_KEY,
        ));
    }

    /**
     * Looks for the values that a model created again needs and nobody knows.
     *
     * @param list<Obstacle> $obstacles
     * @param list<Obstacle> $notices
     */
    private function checkCreated(RevertStore $store, RevertOperation $operation, RevertPlan $plan, array &$obstacles, array &$notices): void
    {
        $object = $operation->object;
        $model = $store->prototype($object->class);
        \assert($model instanceof Model);
        $timestamps = $model->usesTimestamps() ? [$model->getCreatedAtColumn(), $model->getUpdatedAtColumn()] : [];
        foreach ($store->columns($object->class) as $name => $column) {
            if ($name === $model->getKeyName() || \array_key_exists($name, $operation->values)) {
                continue;
            }

            if ($name === ($timestamps[0] ?? null)) {
                $notices[] = new Obstacle(ObstacleKind::MissingValue, $object, \sprintf('%s (%s): its value is not in the audit entries, it becomes the date of the revert.', $object, $name), $name);
            } elseif (!$column['nullable'] && !$column['hasDefault'] && !\in_array($name, $timestamps, true) && !isset($model->getAttributes()[$name])) {
                $obstacles[] = new Obstacle(ObstacleKind::MissingValue, $object, \sprintf('%s (%s): it needs a value, which is not in the audit entries.', $object, $name), $name);
            } elseif ($store->isIgnored($model, $name)) {
                $notices[] = new Obstacle(ObstacleKind::MissingValue, $object, \sprintf('%s (%s): its value is not audited, it is not put back.', $object, $name), $name);
            } elseif ($column['nullable'] && $column['hasDefault'] && !$column['isGenerated'] && !self::isTold($plan, $object, $name)) {
                $notices[] = new Obstacle(ObstacleKind::UnknownState, $object, \sprintf('%s (%s): no audit entry mentions it, it comes back with the default value of the database.', $object, $name), $name);
            }
        }
    }

    /**
     * @param list<Obstacle> $notices
     */
    private function checkLinked(RevertStore $store, RevertOperation $operation, array &$notices): void
    {
        $model = $store->prototype($operation->object->class);
        $relation = $model instanceof Model ? $store->relation($model, (string) $operation->field) : null;
        $columns = array_diff($relation?->getPivotColumns() ?? [], [$relation?->createdAt(), $relation?->updatedAt()]);
        if ([] !== $columns) {
            $notices[] = new Obstacle(ObstacleKind::MissingValue, $operation->object, \sprintf('%s (%s): the other columns of its link to %s are not audited, they are not put back: %s.', $operation->object, $operation->field, $operation->target, implode(', ', $columns)), $operation->field);
        }
    }

    /**
     * Looks for the rows that refer to the models to delete, by the foreign keys of the database, and that the plan
     * leaves there.
     *
     * @param list<Obstacle> $obstacles
     */
    private function checkReferrers(RevertStore $store, RevertPlan $plan, array &$obstacles): void
    {
        /** @var array<string, list<array{Reference, Model}>> $deleted by table */
        $deleted = [];
        foreach ($plan->operations as $operation) {
            $model = OperationKind::Delete === $operation->kind ? $store->find($operation->object) : null;
            if ($model instanceof Model && null === $store->deletedAtColumn($model)) {
                $deleted[$model->getTable()][] = [$operation->object, $model];
            }
        }

        if ([] === $deleted) {
            return;
        }

        $connection = reset($deleted)[0][1]->getConnection();
        $schema = $connection->getSchemaBuilder();
        // from Laravel 12 on, the tables of the other schemas are listed too
        $tables = method_exists($schema, 'getCurrentSchemaListing') ? $schema->getTables($schema->getCurrentSchemaListing()) : $schema->getTables();
        foreach ($tables as $table) {
            $table = $store->withoutPrefix($table['name']);
            foreach ($store->foreignKeys($table) as $column => [$foreignTable, $foreignColumn]) {
                foreach ($deleted[$foreignTable] ?? [] as [$object, $model]) {
                    $query = $connection->table($table)->where($column, $model->getAttributes()[$foreignColumn] ?? null);
                    if (self::isLeft($query, $store, $plan, $table, $column)) {
                        $obstacles[] = new Obstacle(ObstacleKind::Referenced, $object, \sprintf('%s: a row of the table "%s" (%s) refers to it, it cannot be deleted.', $object, $table, $column));
                    }
                }
            }
        }
    }

    /**
     * Whether some rows of a table stay, once the plan has deleted the others or made them refer to something else.
     */
    private static function isLeft(Builder $query, RevertStore $store, RevertPlan $plan, string $table, string $column): bool
    {
        $keys = [];

        /** @var array<string, array{string, string, array<string, true>}> $links the pairs that the plan unlinks, by columns */
        $links = [];
        foreach ($plan->operations as $operation) {
            $model = $store->find($operation->object);
            if (!$model instanceof Model) {
                continue;
            }

            if (OperationKind::Unlink === $operation->kind) {
                $relation = $store->relation($model, (string) $operation->field);
                if ($relation?->getTable() === $table) {
                    $columns = [$relation->getForeignPivotKeyName(), $relation->getRelatedPivotKeyName()];
                    $links[implode("\0", $columns)] ??= [...$columns, []];
                    $links[implode("\0", $columns)][2][self::pair($model->getAttributes()[$relation->getParentKeyName()] ?? null, $operation->target?->id)] = true;
                }
            } elseif ($model->getTable() === $table && (OperationKind::Delete === $operation->kind ? null === $store->deletedAtColumn($model) : \array_key_exists($column, $operation->values))) {
                $keys[$model->getKeyName()][] = $model->getKey();
            }
        }

        foreach ($keys as $keyName => $values) {
            foreach (array_chunk($values, 500) as $chunk) {
                $query->whereNotIn($keyName, $chunk);
            }
        }

        if ([] === $links) {
            return $query->exists();
        }

        // compared here: a condition for each pair is more than a database accepts
        foreach ($query->cursor() as $row) {
            $row = (array) $row;
            if (!array_any($links, static fn (array $link): bool => isset($link[2][self::pair($row[$link[0]] ?? null, $row[$link[1]] ?? null)]))) {
                return true;
            }
        }

        return false;
    }

    private static function pair(mixed $parent, mixed $related): string
    {
        return (\is_scalar($parent) ? $parent : '')."\0".(\is_scalar($related) ? $related : '');
    }

    /**
     * Writes an operation. Returns false when a listener of the application refused it.
     */
    private function write(RevertStore $store, RevertOperation $operation): bool
    {
        if (OperationKind::Create === $operation->kind) {
            return $this->create($store, $operation);
        }

        $model = $store->find($operation->object);
        \assert($model instanceof Model);

        switch ($operation->kind) {
            case OperationKind::Update:
                $this->fill($store, $operation->object, $model, $operation->values);
                $timestamps = $model->timestamps;
                // created again by the plan, with its dates
                $model->timestamps = $timestamps && !$model->wasRecentlyCreated;

                try {
                    return $model->save();
                } finally {
                    $model->timestamps = $timestamps;
                }

            case OperationKind::Restore:
                // the application may have restored it with another one
                $model->refresh();
                $this->fill($store, $operation->object, $model, $operation->values);

                if (null === $model->getAttribute((string) $store->deletedAtColumn($model))) {
                    return $model->save();
                }

                return method_exists($model, 'restore') && false !== $model->restore();

            case OperationKind::Delete:
                return true === $model->delete();

            case OperationKind::Link:
                $store->relation($model, (string) $operation->field)?->attach($operation->target?->id);

                // attach() does not tell that a listener of the pivot refused it
                return $operation->target instanceof Reference && 0 < $store->countLinks($operation->object, (string) $operation->field, $operation->target);

            case OperationKind::Unlink:
                return 0 < $store->relation($model, (string) $operation->field)?->detach([$operation->target?->id]);
        }
    }

    /**
     * Creates a model again with its key, which Eloquent takes for an assigned one the time of the INSERT. The listeners of
     * "saving" and "creating" take it for a new model (a slug, a token…): the values of the plan are written back after
     * them.
     */
    private function create(RevertStore $store, RevertOperation $operation): bool
    {
        $prototype = $store->prototype($operation->object->class);
        \assert($prototype instanceof Model);
        $model = $prototype->newInstance();
        $id = $operation->object->id;
        $this->fill($store, $operation->object, $model, [$model->getKeyName() => 'int' === $model->getKeyType() ? (int) $id : $id] + $operation->values);
        $values = array_intersect_key($model->getAttributes(), $operation->values + [$model->getKeyName() => true]);

        $dispatcher = Model::getEventDispatcher();
        if ($dispatcher instanceof Dispatcher) {
            Model::setEventDispatcher(new class($dispatcher, $model, $values) extends NullDispatcher {
                /**
                 * @param array<string, mixed> $values
                 */
                public function __construct(Dispatcher $dispatcher, private readonly Model $model, private readonly array $values)
                {
                    parent::__construct($dispatcher);
                }

                #[\Override]
                public function dispatch($event, $payload = [], $halt = false): ?array
                {
                    return $this->dispatcher->dispatch($event, $payload, $halt);
                }

                #[\Override]
                public function until($event, $payload = []): mixed
                {
                    $result = $this->dispatcher->until($event, $payload);
                    if (!$this->model->exists) {
                        $this->model->setRawAttributes([...$this->model->getAttributes(), ...$this->values]);
                    }

                    return $result;
                }
            });
        }

        $incrementing = $model->getIncrementing();
        $model->setIncrementing(false);

        try {
            $isSaved = $model->save();
        } finally {
            $model->setIncrementing($incrementing);
            if ($dispatcher instanceof Dispatcher) {
                Model::setEventDispatcher($dispatcher);
            }
        }

        $store->set($operation->object, $model);

        return $isSaved;
    }

    /**
     * A creation that writes null in the nullable columns that no entry mentions, when the model gives them a default value
     * ($attributes): the entry of a creation leaves out the empty ones only.
     *
     * @param list<Obstacle> $notices
     */
    private static function withoutDefaults(RevertStore $store, RevertOperation $operation, RevertPlan $plan, array &$notices): RevertOperation
    {
        $object = $operation->object;
        $model = $store->prototype($object->class);
        \assert($model instanceof Model);
        $values = $operation->values;
        foreach ($model->getAttributes() as $name => $value) {
            $name = (string) $name;
            $field = $store->field($object->class, $name);
            if (null === $value || \array_key_exists($name, $values) || !$field instanceof Field || !$field->nullable
                || $store->isIgnored($model, $name)
                // an entry mentions it, without its value
                || self::isTold($plan, $object, $name)
            ) {
                continue;
            }

            $values[$name] = null;
            $notices[] = new Obstacle(ObstacleKind::UnknownState, $object, \sprintf('%s (%s): no audit entry mentions it, it comes back empty instead of with its default value.', $object, $name), $name);
        }

        return new RevertOperation($operation->kind, $object, $operation->label, $values, $operation->previous);
    }

    /**
     * Whether an obstacle or a notice of the plan is about a column.
     */
    private static function isTold(RevertPlan $plan, Reference $object, string $name): bool
    {
        return array_any([...$plan->obstacles, ...$plan->notices], static fn (Obstacle $obstacle): bool => $name === $obstacle->field && (string) $object === (string) $obstacle->object);
    }

    /**
     * Writes the raw values of the columns, without the mutators nor the casts of the model.
     *
     * @param array<string, mixed> $values
     */
    private function fill(RevertStore $store, Reference $object, Model $model, array $values): void
    {
        foreach ($values as $name => $value) {
            $values[$name] = $store->rawValue($object, $model, $name, $value);
        }

        $model->setRawAttributes([...$model->getAttributes(), ...$values]);
    }

    /**
     * A model event of the application may delete other models with the ones of the plan: the action did not create
     * them.
     */
    private function checkRemoved(Connection $connection, RevertPlan $plan, int $before): void
    {
        $planned = [];
        foreach ($plan->operations as $operation) {
            if (OperationKind::Delete === $operation->kind) {
                $planned[(string) $operation->object] = true;
            }
        }

        $obstacles = [];
        foreach (\array_slice($this->provider->getCurrentTransaction($connection)?->getRemoved() ?? [], $before) as $dto) {
            $id = $dto->getId();
            $object = new Reference($dto->source::class, \is_scalar($id) || $id instanceof \Stringable ? (string) $id : '');
            if (!isset($planned[(string) $object])) {
                $obstacles[] = new Obstacle(ObstacleKind::Referenced, $object, \sprintf('%s: it would be deleted too, but the action did not create it.', $object));
            }
        }

        if ([] !== $obstacles) {
            throw new RevertException($plan->with($obstacles));
        }
    }

    /**
     * @param non-empty-list<string> $transactionIds
     */
    private static function rejected(array $transactionIds, Reference $object, string $reason, ?\Throwable $previous = null): RevertException
    {
        return new RevertException(new RevertPlan($transactionIds, [], [new Obstacle(ObstacleKind::Rejected, $object, \sprintf('%s: %s.', $object, mb_rtrim($reason, '.')))]), $previous);
    }
}
