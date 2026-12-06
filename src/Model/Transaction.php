<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Eloquent\Model;

use DH\Auditor\Blame\BlameContext;
use DH\Auditor\Model\Transaction as BaseTransaction;

final class Transaction extends BaseTransaction
{
    /** @var \WeakMap<object, ?string> extra_data JSON overrides keyed by removed model */
    private \WeakMap $removeExtras;

    /** @var \WeakMap<object, list<RootReference>> audit roots keyed by model, collected when the change is made */
    private \WeakMap $roots;

    /**
     * Blame context in force when the first change of the transaction was recorded.
     */
    private ?BlameContext $blameContext = null;

    public function __construct(public readonly string $connectionName)
    {
        $this->removeExtras = new \WeakMap();
        $this->roots = new \WeakMap();
    }

    /**
     * Remove an entity and optionally override the extra_data for this specific audit entry.
     */
    public function removeWithExtraData(object $source, mixed $id, ?string $extraData): void
    {
        parent::remove($source, $id);
        $this->removeExtras[$source] = $extraData;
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

    public function setBlameContext(?BlameContext $blameContext): void
    {
        $this->blameContext = $blameContext;
    }

    public function getBlameContext(): ?BlameContext
    {
        return $this->blameContext;
    }

    #[\Override]
    public function reset(): void
    {
        parent::reset();
        $this->removeExtras = new \WeakMap();
        $this->roots = new \WeakMap();
        $this->blameContext = null;
    }
}
