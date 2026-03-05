<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Eloquent\Model;

use DH\Auditor\Model\Transaction as BaseTransaction;

final class Transaction extends BaseTransaction
{
    /** @var \WeakMap<object, ?string> extra_data JSON overrides keyed by removed model */
    private \WeakMap $removeExtras;

    public function __construct(public readonly string $connectionName)
    {
        $this->removeExtras = new \WeakMap();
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

    #[\Override]
    public function reset(): void
    {
        parent::reset();
        $this->removeExtras = new \WeakMap();
    }
}
