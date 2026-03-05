<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Eloquent\Auditing\Transaction;

use DH\Auditor\Model\TransactionInterface;
use DH\Auditor\Transaction\TransactionHydratorInterface;

/**
 * No-op hydrator: Eloquent changes are captured at event time, not from a UoW snapshot.
 * The EloquentSubscriber populates the Transaction directly during model events.
 */
final readonly class TransactionHydrator implements TransactionHydratorInterface
{
    public function hydrate(TransactionInterface $transaction): void
    {
        // Intentional no-op: data is captured in EloquentSubscriber at model event time.
    }
}
