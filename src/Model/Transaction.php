<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Eloquent\Model;

use DH\Auditor\Blame\BlameContext;
use DH\Auditor\Model\Transaction as BaseTransaction;

final class Transaction extends BaseTransaction
{
    /** @var \WeakMap<object, ?string> extra_data JSON overrides keyed by removed model */
    private \WeakMap $removeExtras;

    /** @var \WeakMap<object, array<string, mixed>> attributes of removed models before their removal ("full_snapshot_on_remove") */
    private \WeakMap $removalSnapshots;

    /** @var \WeakMap<object, list<RootReference>> audit roots keyed by model, collected when the change is made */
    private \WeakMap $roots;

    /** @var \WeakMap<object, true> models that describe the rows changed by a direct statement */
    private \WeakMap $direct;

    /** Why the changes of the transaction cannot be committed, null when they can. */
    private ?\Throwable $failure = null;

    /**
     * Blame context in force when the first change of the transaction was recorded.
     */
    private ?BlameContext $blameContext = null;

    public function __construct(public readonly string $connectionName)
    {
        $this->removeExtras = new \WeakMap();
        $this->removalSnapshots = new \WeakMap();
        $this->roots = new \WeakMap();
        $this->direct = new \WeakMap();
    }

    /**
     * Remove an entity and optionally override the extra_data for this specific audit entry.
     */
    public function removeWithExtraData(object $source, mixed $id, ?string $extraData): void
    {
        // a model removed twice (a soft delete, then a force delete) has one remove entry, for its first removal
        foreach ($this->getRemoved() as $dto) {
            if ($dto->source === $source) {
                return;
            }
        }

        parent::remove($source, $id);
        $this->removeExtras[$source] = $extraData;
    }

    /**
     * Keeps the attributes of a removed model as they were before its removal ("full_snapshot_on_remove"). A model
     * removed twice in the transaction (a soft delete, then a force delete) has one remove entry, for its first
     * removal: its first snapshot is kept.
     *
     * @param array<string, mixed> $attributes
     */
    public function setRemovalSnapshot(object $source, array $attributes): void
    {
        $this->removalSnapshots[$source] ??= $attributes;
    }

    /**
     * Returns the attributes of a removed model before its removal, or null when they were not kept.
     *
     * @return null|array<string, mixed>
     */
    public function getRemovalSnapshot(object $source): ?array
    {
        return $this->removalSnapshots[$source] ?? null;
    }

    /**
     * Returns the extra_data JSON override for a removed model, or null if none.
     */
    public function getRemoveExtraData(object $source): ?string
    {
        return $this->removeExtras[$source] ?? null;
    }

    /**
     * Adds audit roots of a model: a model changed several times in the transaction belongs to every root it was
     * attached to.
     *
     * @param list<RootReference> $references
     */
    public function addRoots(object $model, array $references): void
    {
        $roots = [];
        foreach ([...$this->roots[$model] ?? [], ...$references] as $reference) {
            $roots[$reference->key()] = $reference;
        }

        $this->roots[$model] = array_values($roots);
    }

    public function hasRoots(object $model): bool
    {
        return isset($this->roots[$model]);
    }

    /**
     * @return list<RootReference>
     */
    public function getRoots(object $model): array
    {
        return $this->roots[$model] ?? [];
    }

    /**
     * Marks a model made to describe a row changed by a direct statement (`direct_queries: 'audit'`).
     */
    public function markDirect(object $model): void
    {
        $this->direct[$model] = true;
    }

    public function isDirect(object $model): bool
    {
        return isset($this->direct[$model]);
    }

    /**
     * Some changes of the transaction could not be recorded: it is not to be committed. The first reason is kept.
     */
    public function fail(\Throwable $failure): void
    {
        $this->failure ??= $failure;
    }

    public function getFailure(): ?\Throwable
    {
        return $this->failure;
    }

    public function setBlameContext(?BlameContext $blameContext): void
    {
        $this->blameContext = $blameContext;
    }

    public function getBlameContext(): ?BlameContext
    {
        return $this->blameContext;
    }

    /**
     * State of the transaction when a savepoint is created (a nested database transaction begins), for rollbackTo().
     *
     * @return array{counts: array{int, int, int, int, int}, roots: \WeakMap<object, list<RootReference>>, removal_snapshots: \WeakMap<object, array<string, mixed>>, failure: ?\Throwable}
     */
    public function savepoint(): array
    {
        return [
            'counts' => [\count($this->getInserted()), \count($this->getUpdated()), \count($this->getRemoved()), \count($this->getAssociated()), \count($this->getDissociated())],
            'roots' => clone $this->roots,
            'removal_snapshots' => clone $this->removalSnapshots,
            'failure' => $this->failure,
        ];
    }

    /**
     * Forgets the changes recorded since a savepoint: the nested database transaction they belong to was rolled back.
     *
     * @param array{counts: array{int, int, int, int, int}, roots: \WeakMap<object, list<RootReference>>, removal_snapshots: \WeakMap<object, array<string, mixed>>, failure: ?\Throwable} $savepoint
     */
    public function rollbackTo(array $savepoint): void
    {
        [$inserted, $updated, $removed, $associated, $dissociated] = $savepoint['counts'];
        $insertions = \array_slice($this->getInserted(), 0, $inserted);
        $updates = \array_slice($this->getUpdated(), 0, $updated);
        $removals = \array_slice($this->getRemoved(), 0, $removed);
        $associations = \array_slice($this->getAssociated(), 0, $associated);
        $dissociations = \array_slice($this->getDissociated(), 0, $dissociated);

        // the lists of the parent class are private: they are rebuilt (the transaction id is only generated when the
        // transaction is processed)
        parent::reset();
        foreach ($insertions as $dto) {
            parent::insert($dto->source, $dto->getChangeset());
        }

        foreach ($updates as $dto) {
            parent::update($dto->source, $dto->getChangeset());
        }

        foreach ($removals as $dto) {
            parent::remove($dto->source, $dto->getId());
        }

        foreach ($associations as $dto) {
            parent::associate($dto->source, $dto->getTarget(), $dto->getMapping());
        }

        foreach ($dissociations as $dto) {
            parent::dissociate($dto->source, $dto->getTarget(), $dto->getMapping());
        }

        $this->roots = clone $savepoint['roots'];
        $this->removalSnapshots = clone $savepoint['removal_snapshots'];
        $this->failure = $savepoint['failure'];
    }

    #[\Override]
    public function reset(): void
    {
        parent::reset();
        $this->removeExtras = new \WeakMap();
        $this->removalSnapshots = new \WeakMap();
        $this->roots = new \WeakMap();
        $this->direct = new \WeakMap();
        $this->failure = null;
        $this->blameContext = null;
    }
}
