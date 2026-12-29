<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Eloquent\Auditing\Event;

use DH\Auditor\Provider\Eloquent\Auditing\Integrity\ChainHeads;
use DH\Auditor\Provider\Eloquent\Auditing\Root\RootResolver;
use DH\Auditor\Provider\Eloquent\Configuration;
use DH\Auditor\Provider\Eloquent\EloquentProvider;
use DH\Auditor\Provider\Eloquent\Model\PivotTarget;
use DH\Auditor\Provider\Eloquent\Model\RootReference;
use DH\Auditor\Provider\Eloquent\Model\Transaction;
use DH\Auditor\Provider\Eloquent\Persistence\AuditInsertBuffer;
use DH\Auditor\Provider\Eloquent\Tests\Auditing\Event\EloquentSubscriberTest;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseTransactionRecord;
use Illuminate\Database\DatabaseTransactionsManager;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\Pivot;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Database\Events\TransactionCommitting;
use Illuminate\Database\Events\TransactionRolledBack;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Listens to Eloquent model events and DB transaction events, buffers changes into
 * Transaction objects, and flushes them via TransactionManager at the right time.
 *
 * M2M pivot auditing requires BelongsToMany relations to use a custom Pivot model class
 * via `->using(SomePivot::class)`. Standard `attach()`/`detach()` without a custom pivot
 * class performs raw SQL and does not fire Eloquent model events.
 *
 * @see EloquentSubscriberTest
 */
final class EloquentSubscriber implements ResetInterface
{
    /**
     * Extra data of the removal of a soft deleted model.
     *
     * @internal
     */
    public const string SOFT_DELETE = '{"soft_delete":true}';

    /** @var array<string, Transaction> Active transactions keyed by connection name */
    private array $transactions = [];

    /** @var \WeakMap<Model, array<string, mixed>> Attributes captured in 'creating' (before ID assigned) */
    private \WeakMap $pendingInserts;

    /** @var \WeakMap<Model, array{dirty: array<string, mixed>, originals: array<string, mixed>}> */
    private \WeakMap $pendingUpdates;

    /** @var \WeakMap<Model, mixed> Entity IDs captured in 'deleting' */
    private \WeakMap $pendingDeletes;

    /** @var \WeakMap<Model, bool> Tracks whether a delete is a soft-delete */
    private \WeakMap $pendingSoftDeletes;

    /** @var \WeakMap<Model, list<RootReference>> Audit roots captured in 'deleting' (before the row is gone) */
    private \WeakMap $pendingRoots;

    /** @var \WeakMap<Model, array<string, mixed>> Attributes captured in 'deleting' when "full_snapshot_on_remove" is on */
    private \WeakMap $pendingSnapshots;

    private ?RootResolver $rootResolver = null;

    /** @var array<string, true> connections whose outermost transaction is being committed: its changes were processed */
    private array $committing = [];

    /** Dispatcher the subscriber listens to, null until it is registered. */
    private ?Dispatcher $dispatcher = null;

    /** @var null|\Closure(Connection): ?DatabaseTransactionsManager reads the transaction manager of a connection */
    private static ?\Closure $transactionsManager = null;

    /**
     * State of the buffered changes when each nested transaction began, by connection and transaction level (null
     * when nothing was buffered yet).
     *
     * @var array<string, array<int, null|array{counts: array{int, int, int, int, int}, roots: \WeakMap<object, list<RootReference>>, removal_snapshots: \WeakMap<object, array<string, mixed>>, failure: ?\Throwable}>>
     */
    private array $savepoints = [];

    public function __construct(private readonly EloquentProvider $provider)
    {
        $this->pendingInserts = new \WeakMap();
        $this->pendingUpdates = new \WeakMap();
        $this->pendingDeletes = new \WeakMap();
        $this->pendingSoftDeletes = new \WeakMap();
        $this->pendingRoots = new \WeakMap();
        $this->pendingSnapshots = new \WeakMap();
    }

    /**
     * Resets the subscriber state for long-running processes (e.g. Laravel Queue workers).
     *
     * Clears all buffered transaction data and pending change state so the next
     * message/job starts with a clean slate.
     */
    public function reset(): void
    {
        $this->transactions = [];
        $this->savepoints = [];
        $this->committing = [];
        $this->pendingInserts = new \WeakMap();
        $this->pendingUpdates = new \WeakMap();
        $this->pendingDeletes = new \WeakMap();
        $this->pendingSoftDeletes = new \WeakMap();
        $this->pendingRoots = new \WeakMap();
        $this->pendingSnapshots = new \WeakMap();
    }

    /**
     * The changes buffered for a connection, null when there is none.
     */
    public function getTransaction(string $connectionName): ?Transaction
    {
        return $this->transactions[$connectionName] ?? null;
    }

    /**
     * Register all event listeners on the Eloquent/DB event dispatcher.
     */
    public function register(Dispatcher $dispatcher): void
    {
        $this->dispatcher = $dispatcher;
        $dispatcher->listen('eloquent.creating: *', $this->onCreating(...));
        $dispatcher->listen('eloquent.created: *', $this->onCreated(...));
        $dispatcher->listen('eloquent.updating: *', $this->onUpdating(...));
        $dispatcher->listen('eloquent.updated: *', $this->onUpdated(...));
        $dispatcher->listen('eloquent.deleting: *', $this->onDeleting(...));
        $dispatcher->listen('eloquent.deleted: *', $this->onDeleted(...));
        $dispatcher->listen('eloquent.restoring: *', $this->onRestoring(...));
        $dispatcher->listen('eloquent.restored: *', $this->onRestored(...));
        $dispatcher->listen(TransactionBeginning::class, $this->onTransactionBeginning(...));
        $dispatcher->listen(TransactionCommitting::class, $this->onTransactionCommitting(...));
        $dispatcher->listen(TransactionCommitted::class, $this->onTransactionCommitted(...));
        $dispatcher->listen(TransactionRolledBack::class, $this->onTransactionRolledBack(...));
    }

    /**
     * Whether the subscriber listens to the events of $dispatcher.
     *
     * @internal
     */
    public function isListeningTo(?Dispatcher $dispatcher): bool
    {
        return $dispatcher instanceof Dispatcher && $dispatcher === $this->dispatcher;
    }

    // -------------------------------------------------------------------------
    // DIRECT QUERIES (see DirectQueryAuditor)
    // -------------------------------------------------------------------------

    /**
     * Whether a change made now on the connection is committed right away: outside of any transaction, or in the
     * transaction of a test.
     *
     * @internal
     */
    public function isAutoCommit(Connection $connection): bool
    {
        $level = $connection->transactionLevel();

        return 0 === $level || (1 === $level && $this->isInTestTransaction($connection));
    }

    /**
     * Adds the changes of a direct statement to those of the current transaction.
     *
     * @internal
     *
     * @param list<array{Model, array{dirty: array<string, mixed>, originals: array<string, mixed>}}> $updates
     * @param list<array{Model, null|array<string, mixed>, null|string, null|list<RootReference>}>    $removals   model, snapshot, extra data, roots
     * @param list<Model>                                                                             $insertions
     */
    public function addDirectChanges(Connection $connection, array $updates, array $removals, array $insertions = []): void
    {
        $transaction = $this->getOrCreateTransaction($connection);
        foreach ($insertions as $model) {
            $transaction->insert($model, $model->getAttributes());
            $transaction->markDirect($model);
            $this->collectRoots($transaction, $model);
        }

        foreach ($updates as [$model, $changeset]) {
            $transaction->update($model, $changeset);
            $transaction->markDirect($model);
            $this->collectRoots($transaction, $model, $changeset['originals']);
        }

        foreach ($removals as [$model, $snapshot, $extraData, $roots]) {
            $transaction->removeWithExtraData($model, $model->getKey(), $extraData);
            $transaction->markDirect($model);
            if (null !== $snapshot) {
                $transaction->setRemovalSnapshot($model, $snapshot);
            }

            if (null !== $roots) {
                $transaction->addRoots($model, $roots);
            }
        }
    }

    /**
     * The changes of a direct statement that ran in the current transaction could not be recorded: that transaction can
     * no longer be committed, only rolled back (to a savepoint older than the statement at least).
     *
     * @internal
     */
    public function refuseCommit(Connection $connection, \Throwable $failure): void
    {
        if ($this->isListeningTo($connection->getEventDispatcher())) {
            // on another connection, neither the commit nor the rollback of the transaction would be heard
            $this->getOrCreateTransaction($connection)->fail($failure);
        }
    }

    /**
     * Writes the changes recorded in auto-commit mode.
     *
     * @internal
     */
    public function flush(Connection $connection): void
    {
        $this->maybeFlush($connection);
    }

    /**
     * The current audit roots of a model, null when it has none.
     *
     * @internal
     *
     * @return null|list<RootReference>
     */
    public function resolveRoots(Model $model): ?array
    {
        return $this->hasRoots($model) ? $this->rootResolver()->resolve($model) : null;
    }

    // -------------------------------------------------------------------------
    // INSERT
    // -------------------------------------------------------------------------

    public function onCreating(string $event, array $payload): void
    {
        $model = $payload[0] ?? null;
        if (!$model instanceof Model || $model instanceof Pivot) {
            return;
        }

        if (!$this->provider->isAudited($model)) {
            return;
        }

        $this->pendingInserts[$model] = $model->getAttributes();
    }

    public function onCreated(string $event, array $payload): void
    {
        $model = $payload[0] ?? null;
        if (!$model instanceof Model) {
            return;
        }

        // Pivot models → handle as M2M associate
        if ($model instanceof Pivot) {
            $this->handlePivotCreated($model);

            return;
        }

        if (!$this->provider->isAudited($model)) {
            return;
        }

        $attributes = $this->pendingInserts[$model] ?? $model->getAttributes();
        // the key is set by the INSERT: diff() leaves a generated key out unless "audited_columns" lists it
        $attributes[$model->getKeyName()] = $model->getKey();
        unset($this->pendingInserts[$model]);

        $transaction = $this->getOrCreateTransaction($model->getConnection());
        $transaction->insert($model, $attributes);
        $this->collectRoots($transaction, $model);
        $this->maybeFlush($model->getConnection());
    }

    // -------------------------------------------------------------------------
    // UPDATE
    // -------------------------------------------------------------------------

    public function onUpdating(string $event, array $payload): void
    {
        $model = $payload[0] ?? null;
        if (!$model instanceof Model || $model instanceof Pivot) {
            return;
        }

        if (!$this->provider->isAudited($model)) {
            return;
        }

        $dirty = $model->getDirty();
        $originals = [];
        foreach (array_keys($dirty) as $field) {
            $originals[$field] = $model->getRawOriginal($field);
        }

        $this->pendingUpdates[$model] = ['dirty' => $dirty, 'originals' => $originals];
    }

    public function onUpdated(string $event, array $payload): void
    {
        $model = $payload[0] ?? null;
        if (!$model instanceof Model || $model instanceof Pivot) {
            return;
        }

        if (!$this->provider->isAudited($model)) {
            return;
        }

        $changeset = $this->pendingUpdates[$model] ?? $this->writtenChanges($model);
        unset($this->pendingUpdates[$model]);

        if ([] === $changeset['dirty']) {
            return;
        }

        $transaction = $this->getOrCreateTransaction($model->getConnection());
        $transaction->update($model, $changeset);
        $this->collectRoots($transaction, $model, $changeset['originals']);
        $this->maybeFlush($model->getConnection());
    }

    // -------------------------------------------------------------------------
    // DELETE / SOFT-DELETE
    // -------------------------------------------------------------------------

    public function onDeleting(string $event, array $payload): void
    {
        $model = $payload[0] ?? null;
        if (!$model instanceof Model || $model instanceof Pivot) {
            return;
        }

        if (!$this->provider->isAudited($model)) {
            return;
        }

        $this->pendingDeletes[$model] = $model->getKey();

        // the snapshot is the stored state, taken before the removal: a soft delete changes the deletion date (and the
        // update date), and the unsaved changes of the model are not written by the removal
        $configuration = $this->provider->getConfiguration();
        if ($configuration instanceof Configuration && $configuration->isFullSnapshotOnRemoveEnabled()) {
            $this->pendingSnapshots[$model] = $model->getRawOriginal();
        }

        // the roots are resolved while the row (and the rows its relations point to) still exist
        if ($this->hasRoots($model)) {
            $this->pendingRoots[$model] = $this->rootResolver()->resolve($model);
        }

        // Detect soft-delete: model uses SoftDeletes trait and is not force-deleting
        if (method_exists($model, 'isForceDeleting') && !$model->isForceDeleting()) {
            $this->pendingSoftDeletes[$model] = true;
        }
    }

    public function onDeleted(string $event, array $payload): void
    {
        $model = $payload[0] ?? null;
        if (!$model instanceof Model) {
            return;
        }

        // Pivot models → handle as M2M dissociate
        if ($model instanceof Pivot) {
            $this->handlePivotDeleted($model);

            return;
        }

        if (!$this->provider->isAudited($model)) {
            return;
        }

        if (!isset($this->pendingDeletes[$model])) {
            // "deleting" was halted by a listener of the application: what it captures is read now
            $this->onDeleting($event, $payload);
            if (isset($this->pendingSnapshots[$model], $this->pendingSoftDeletes[$model])) {
                // a soft delete has replaced the stored dates: the snapshot leaves them out rather than give the new ones
                $this->pendingSnapshots[$model] = array_diff_key($this->pendingSnapshots[$model], array_flip([$model->getDeletedAtColumn(), (string) $model->getUpdatedAtColumn()]));
            }
        }

        $id = $this->pendingDeletes[$model] ?? $model->getKey();
        $isSoftDelete = $this->pendingSoftDeletes[$model] ?? false;
        $roots = $this->pendingRoots[$model] ?? null;
        $snapshot = $this->pendingSnapshots[$model] ?? null;
        unset($this->pendingDeletes[$model], $this->pendingSoftDeletes[$model], $this->pendingRoots[$model], $this->pendingSnapshots[$model]);

        $extraData = $isSoftDelete ? self::SOFT_DELETE : null;

        $transaction = $this->getOrCreateTransaction($model->getConnection());
        $transaction->removeWithExtraData($model, $id, $extraData);
        if (null !== $snapshot) {
            $transaction->setRemovalSnapshot($model, $snapshot);
        }
        if (null !== $roots) {
            $transaction->addRoots($model, $roots);
        }
        $this->maybeFlush($model->getConnection());
    }

    // -------------------------------------------------------------------------
    // SOFT-DELETE RESTORE
    // -------------------------------------------------------------------------

    public function onRestoring(string $event, array $payload): void
    {
        $model = $payload[0] ?? null;
        if (!$model instanceof Model || !$this->provider->isAudited($model)) {
            return;
        }

        $deletedAtColumn = method_exists($model, 'getDeletedAtColumn') ? $model->getDeletedAtColumn() : 'deleted_at';
        $this->pendingUpdates[$model] = [
            'dirty' => [$deletedAtColumn => null],
            'originals' => [$deletedAtColumn => $model->getRawOriginal($deletedAtColumn)],
        ];
    }

    public function onRestored(string $event, array $payload): void
    {
        $model = $payload[0] ?? null;
        if (!$model instanceof Model || !$this->provider->isAudited($model)) {
            return;
        }

        $changeset = $this->pendingUpdates[$model] ?? ['dirty' => [], 'originals' => []];
        unset($this->pendingUpdates[$model]);

        if ([] === $changeset['dirty']) {
            return;
        }

        $transaction = $this->getOrCreateTransaction($model->getConnection());
        $transaction->update($model, $changeset);
        $this->collectRoots($transaction, $model, $changeset['originals']);
        $this->maybeFlush($model->getConnection());
    }

    // -------------------------------------------------------------------------
    // DB TRANSACTION EVENTS
    // -------------------------------------------------------------------------

    /**
     * A nested transaction is a savepoint: the state of the buffered changes is kept to forget the changes made
     * inside it if it is rolled back.
     */
    public function onTransactionBeginning(TransactionBeginning $event): void
    {
        $connection = $event->connection;
        $connectionName = $event->connectionName;
        $level = $connection->transactionLevel();
        if (1 === $level) {
            $this->forgetLostTransaction($connection);
        }

        $this->savepoints[$connectionName][$level] = isset($this->transactions[$connectionName])
            ? $this->transactions[$connectionName]->savepoint()
            : null;

        // Inside a test transaction, no TransactionCommitting is fired when a transaction of the application commits:
        // its changes are written by an after-commit callback, registered first on each transaction that begins so
        // that it runs before the callbacks of the application (those of the deepest transactions run first).
        if ($this->isInTestTransaction($connection)) {
            $connection->afterCommit(fn () => $this->flushTestTransaction($connection));
        }
    }

    /**
     * The changes are processed just before the outermost transaction is committed, so that the audit entries are
     * written in the same database transaction as the changes. When writing them fails, the transaction is rolled
     * back and the exception is thrown again: neither the changes nor their audit entries are committed.
     */
    public function onTransactionCommitting(TransactionCommitting $event): void
    {
        $connection = $event->connection;
        $connectionName = $event->connectionName;

        // Illuminate fires it before committing the outermost transaction only, never on a savepoint release
        try {
            // a listener of the entries may save audited models too: their changes belong to the same transaction
            while (isset($this->transactions[$connectionName])) {
                $transaction = $this->transactions[$connectionName];
                unset($this->transactions[$connectionName]);
                $this->process($transaction, $connection);
            }

            $this->committing[$connectionName] = true;
        } catch (\Throwable $throwable) {
            // Connection::transaction() does not roll back when the commit fails: it only lowers its level
            try {
                $connection->rollBack();
            } catch (\Throwable) {
                // the exception of the audit is the one to report
            }

            throw $throwable;
        }
    }

    /**
     * The commit of a nested transaction (a savepoint release) writes nothing: its savepoint is forgotten. After the one
     * of the outermost transaction, only the changes made by a listener of TransactionCommitting that ran after the
     * subscriber are left: they are committed, and written on their own.
     *
     * Inside a test transaction, the changes of a transaction of the application not written by its after-commit
     * callback yet are written once it commits: the transaction manager runs the callbacks right away when it counts
     * the transaction among the test transactions (after a test transaction of another connection was rolled back).
     */
    public function onTransactionCommitted(TransactionCommitted $event): void
    {
        $this->forgetSavepointsAbove($event->connectionName, $event->connection->transactionLevel());
        unset($this->committing[$event->connectionName]);
        if (0 === $event->connection->transactionLevel()) {
            $this->maybeFlush($event->connection);

            return;
        }

        // inside a test transaction, when the transaction manager ran the after-commit callback right away
        $this->flushTestTransaction($event->connection);
    }

    /**
     * Forgets the changes made inside the rolled back transactions: all of them when the outermost one is rolled
     * back, those made since the savepoint otherwise.
     */
    public function onTransactionRolledBack(TransactionRolledBack $event): void
    {
        $connectionName = $event->connectionName;
        $level = $event->connection->transactionLevel();
        $savepoints = $this->savepoints[$connectionName] ?? [];
        $this->forgetSavepointsAbove($connectionName, $level);
        unset($this->committing[$connectionName]);

        if (0 === $level) {
            unset($this->transactions[$connectionName]);

            return;
        }

        // a savepoint created before the subscriber listened is unknown: the changes are kept
        if (!\array_key_exists($level + 1, $savepoints) || !isset($this->transactions[$connectionName])) {
            return;
        }

        $savepoint = $savepoints[$level + 1];
        if (null === $savepoint) {
            // no change was buffered when the rolled back transaction began
            unset($this->transactions[$connectionName]);
        } else {
            $this->transactions[$connectionName]->rollbackTo($savepoint);
        }
    }

    // -------------------------------------------------------------------------
    // Helpers
    // -------------------------------------------------------------------------

    /**
     * The changes "updated" announces, for a model whose "updating" was not heard: Laravel stops at the first listener
     * that answers it, and those of the application (an observer that returns true) run before this one.
     *
     * Laravel has set the update date since: it is left out, as in the other updates, unless it is the only change
     * (touch()).
     *
     * @return array{dirty: array<string, mixed>, originals: array<string, mixed>}
     */
    private function writtenChanges(Model $model): array
    {
        $dirty = $model->getChanges();
        if ($model->usesTimestamps() && 1 < \count($dirty)) {
            unset($dirty[(string) $model->getUpdatedAtColumn()]);
        }

        $originals = [];
        foreach (array_keys($dirty) as $field) {
            // synchronized once the event is dispatched
            $originals[$field] = $model->getRawOriginal($field);
        }

        return ['dirty' => $dirty, 'originals' => $originals];
    }

    private function getOrCreateTransaction(Connection $connection): Transaction
    {
        $connectionName = $connection->getName();
        if (0 === $connection->transactionLevel()) {
            // the change is written right away: nothing can be waiting for a commit
            $this->forgetLostTransaction($connection);
        }

        if (!isset($this->transactions[$connectionName])) {
            $transaction = new Transaction($connectionName);
            // the blame context in force when the first change is made applies to the whole transaction
            $transaction->setBlameContext($this->provider->getAuditor()->getConfiguration()->getBlameContextStack()->current());
            $this->transactions[$connectionName] = $transaction;
        }

        return $this->transactions[$connectionName];
    }

    /**
     * Forgets the changes left by a transaction that ended without any event: Laravel fires none when it replaces or
     * loses the connection ("server has gone away", reconnect(), purge()), and the changes were not committed. Written
     * with the next ones, they would be audited although they never happened.
     *
     * When the connection does not use the dispatcher the subscriber listens to, its commits are unknown too: the
     * changes may be committed, so they are kept. So are the ones made by a listener of TransactionCommitting that ran
     * after the subscriber: Laravel runs the after-commit callbacks, which may save models, before it fires
     * TransactionCommitted.
     */
    private function forgetLostTransaction(Connection $connection): void
    {
        if ($this->isListeningTo($connection->getEventDispatcher()) && !isset($this->committing[$connection->getName()])) {
            unset($this->transactions[$connection->getName()], $this->savepoints[$connection->getName()]);
        }
    }

    /**
     * Resolves the audit roots of a model now, while its relations designate the roots the change belongs to.
     *
     * @param array<string, mixed> $originals original values of the attributes an update changes
     */
    private function collectRoots(Transaction $transaction, Model $model, array $originals = []): void
    {
        if ($this->hasRoots($model)) {
            $transaction->addRoots($model, $this->rootResolver()->resolve($model, $originals));
        }
    }

    private function hasRoots(Model $model): bool
    {
        $configuration = $this->provider->getConfiguration();
        \assert($configuration instanceof Configuration);

        return $configuration->hasRoots($model::class);
    }

    private function rootResolver(): RootResolver
    {
        return $this->rootResolver ??= new RootResolver($this->provider);
    }

    private function forgetSavepointsAbove(string $connectionName, int $level): void
    {
        foreach (array_keys($this->savepoints[$connectionName] ?? []) as $savepointLevel) {
            if ($savepointLevel > $level) {
                unset($this->savepoints[$connectionName][$savepointLevel]);
            }
        }

        if ([] === ($this->savepoints[$connectionName] ?? null)) {
            unset($this->savepoints[$connectionName]);
        }
    }

    /**
     * Turns the changes of a transaction into audit entries and writes them. With a positive `batch_size`, the entries
     * are buffered and written with multi-row INSERT statements once every change is processed (or as soon as
     * `batch_size` entries are buffered); a failure to buffer or write them is thrown.
     *
     * When an audit table is chained, the chain heads are locked first and saved last, in the database transaction
     * of the changes, or in one of its own in auto-commit mode.
     */
    private function process(Transaction $transaction, Connection $connection): void
    {
        $failure = $transaction->getFailure();
        if ($failure instanceof \Throwable) {
            throw new \RuntimeException('The transaction cannot be committed: a direct statement ran in it, whose changes could not be audited. '.$failure->getMessage(), 0, $failure);
        }

        $chainHeads = $this->provider->createChainHeads($connection);
        if (!$chainHeads instanceof ChainHeads) {
            $this->write($transaction);

            return;
        }

        $chainHeads->addTransaction($transaction->getTransactionId());

        $ownTransaction = !$connection->getPdo()->inTransaction();
        if ($ownTransaction) {
            // auto-commit mode: the entries and their heads are written together
            $connection->beginTransaction();
        }

        $previous = $this->provider->useChainHeads($chainHeads);

        try {
            $this->provider->lockChainHeads($chainHeads, $connection, $transaction);
            $this->write($transaction);
            $chainHeads->save();
            if ($ownTransaction) {
                $connection->commit();
            }
        } catch (\Throwable $throwable) {
            if ($ownTransaction) {
                try {
                    $connection->rollBack();
                } catch (\Throwable) {
                    // the exception of the audit is the one to report
                }
            }

            throw $throwable;
        } finally {
            $this->provider->useChainHeads($previous);
        }
    }

    private function write(Transaction $transaction): void
    {
        $batchSize = $this->provider->batchSize();
        if ($batchSize < 1) {
            $this->provider->getTransactionManager()->process($transaction);

            return;
        }

        $buffer = new AuditInsertBuffer($batchSize, $this->provider->prepareRowInsert(...));
        $previous = $this->provider->useInsertBuffer($buffer);

        try {
            $this->provider->getTransactionManager()->process($transaction);
            $buffer->flush();
        } finally {
            // on failure, the buffered entries are dropped with the buffer
            $this->provider->useInsertBuffer($previous);
        }
    }

    /**
     * Whether the connection runs inside a test transaction (Laravel's RefreshDatabase and DatabaseTransactions
     * traits): a transaction of level 1, begun without events and never committed, that the transaction manager of
     * the connection leaves out of the transactions after-commit callbacks wait for (any pending transaction of the
     * connection it leaves out: Laravel begins the test transaction first). The subscriber treats it like the
     * database itself, as Laravel does for these callbacks.
     */
    private function isInTestTransaction(Connection $connection): bool
    {
        $manager = (self::$transactionsManager ??= \Closure::bind(
            static fn (Connection $connection): ?DatabaseTransactionsManager => $connection->transactionsManager,
            null,
            Connection::class,
        ))($connection);
        if (!$manager instanceof DatabaseTransactionsManager) {
            return false;
        }

        $applicable = $manager->callbackApplicableTransactions()->all();
        $name = $connection->getName();
        foreach ($manager->getPendingTransactions() as $record) {
            if ($record instanceof DatabaseTransactionRecord && $record->connection === $name && !\in_array($record, $applicable, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Writes the changes of a transaction of the application once it has committed inside a test transaction. When
     * writing them fails, the changes are rolled back to the savepoint of that transaction, which Laravel does not
     * release, and the exception is thrown: as outside a test, neither the changes nor their audit entries are kept.
     */
    private function flushTestTransaction(Connection $connection): void
    {
        $connectionName = $connection->getName();
        if (1 !== $connection->transactionLevel() || !isset($this->transactions[$connectionName]) || !$this->isInTestTransaction($connection)) {
            return;
        }

        $transaction = $this->transactions[$connectionName];
        unset($this->transactions[$connectionName]);

        try {
            $this->process($transaction, $connection);
        } catch (\Throwable $throwable) {
            try {
                $connection->getPdo()->exec($connection->getQueryGrammar()->compileSavepointRollBack('trans2'));
            } catch (\Throwable) {
                // the exception of the audit is the one to report
            }

            throw $throwable;
        }
    }

    private function maybeFlush(Connection $connection): void
    {
        // If not inside an explicit transaction of the application, flush immediately (auto-commit mode)
        if ($this->isAutoCommit($connection)) {
            $connectionName = $connection->getName();
            if (isset($this->transactions[$connectionName])) {
                $transaction = $this->transactions[$connectionName];
                unset($this->transactions[$connectionName]);
                $this->process($transaction, $connection);
            }
        }
    }

    /**
     * Handle a Pivot model creation as an M2M associate audit entry.
     * Requires the BelongsToMany relation to use ->using(SomePivot::class).
     */
    private function handlePivotCreated(Pivot $model): void
    {
        $this->handlePivot($model, true);
    }

    /**
     * Handle a Pivot model deletion as an M2M dissociate audit entry.
     * Requires the BelongsToMany relation to use ->using(SomePivot::class).
     */
    private function handlePivotDeleted(Pivot $model): void
    {
        $this->handlePivot($model, false);
    }

    private function handlePivot(Pivot $model, bool $attached): void
    {
        $parent = $model->pivotParent;
        if (!$parent instanceof Model || !$this->provider->isAudited($parent)) {
            return;
        }

        $relatedId = $model->getAttribute($model->getRelatedKey());
        $relatedClass = $model->pivotRelated instanceof Model ? $model->pivotRelated::class : null;

        $relation = $this->pivotRelation($model, $parent);
        $target = new PivotTarget($relatedId);
        $mapping = [
            'target_id' => $relatedId,
            'target_class' => $relatedClass,
            'join_table' => $model->getTable(),
            'relation' => $relation?->getRelationName(),
            'related_key' => $relation?->getRelatedKeyName(),
        ];

        $transaction = $this->getOrCreateTransaction($model->getConnection());
        if ($attached) {
            $transaction->associate($parent, $target, $mapping);
        } else {
            $transaction->dissociate($parent, $target, $mapping);
        }

        $this->collectRoots($transaction, $parent);
        $this->maybeFlush($model->getConnection());
    }

    /**
     * The relation a pivot model is saved or deleted through ($post->tags() for $post->tags()->attach()), or null when
     * it is not found. Its name is the relation method, its related key the column of the related model the pivot
     * points to.
     *
     * A pivot model does not know its relation: the BelongsToMany (or MorphToMany) that saves or deletes it in
     * attach(), detach(), sync(), toggle()… is read from the call stack: the innermost one with the parent and the
     * table of the pivot. A pivot saved or deleted by the application itself, outside of these methods, has no
     * relation.
     */
    private function pivotRelation(Pivot $pivot, Model $parent): ?BelongsToMany
    {
        foreach (debug_backtrace(DEBUG_BACKTRACE_PROVIDE_OBJECT | DEBUG_BACKTRACE_IGNORE_ARGS) as $frame) {
            $relation = $frame['object'] ?? null;
            if ($relation instanceof BelongsToMany && $relation->getParent() === $parent && $relation->getTable() === $pivot->getTable()) {
                return $relation;
            }
        }

        return null;
    }
}
