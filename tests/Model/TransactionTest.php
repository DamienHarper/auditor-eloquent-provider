<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Eloquent\Tests\Model;

use DH\Auditor\Provider\Eloquent\Model\Transaction;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[Small]
final class TransactionTest extends TestCase
{
    public function testTheFirstRemovalOfAModelIsKept(): void
    {
        $model = new \stdClass();
        $transaction = new Transaction('default');

        $transaction->removeWithExtraData($model, 1, '{"soft_delete":true}');
        $transaction->setRemovalSnapshot($model, ['title' => 'first']);
        $transaction->removeWithExtraData($model, 1, null);
        $transaction->setRemovalSnapshot($model, ['title' => 'second']);

        $this->assertCount(1, $transaction->getRemoved());
        $this->assertSame('{"soft_delete":true}', $transaction->getRemoveExtraData($model));
        $this->assertSame(['title' => 'first'], $transaction->getRemovalSnapshot($model));
    }

    public function testARolledBackRemovalForgetsItsSnapshot(): void
    {
        $model = new \stdClass();
        $transaction = new Transaction('default');

        $savepoint = $transaction->savepoint();
        $transaction->removeWithExtraData($model, 1, null);
        $transaction->setRemovalSnapshot($model, ['title' => 'rolled back']);
        $transaction->rollbackTo($savepoint);

        $this->assertSame([], $transaction->getRemoved());
        $this->assertNull($transaction->getRemovalSnapshot($model));

        $transaction->removeWithExtraData($model, 1, null);
        $transaction->setRemovalSnapshot($model, ['title' => 'kept']);

        $this->assertSame(['title' => 'kept'], $transaction->getRemovalSnapshot($model));
    }

    public function testResetForgetsTheSnapshots(): void
    {
        $model = new \stdClass();
        $transaction = new Transaction('default');
        $transaction->removeWithExtraData($model, 1, null);
        $transaction->setRemovalSnapshot($model, ['title' => 'gone']);

        $transaction->reset();

        $this->assertNull($transaction->getRemovalSnapshot($model));
    }

    public function testAFailureHoldsUntilItIsRolledBackOrReset(): void
    {
        $first = new \RuntimeException('first');
        $transaction = new Transaction('default');
        $savepoint = $transaction->savepoint();
        $transaction->fail($first);
        $transaction->fail(new \RuntimeException('second'));
        $this->assertSame($first, $transaction->getFailure());

        $transaction->rollbackTo($savepoint);
        $this->assertNull($transaction->getFailure());

        $transaction->fail($first);
        $transaction->reset();
        $this->assertNull($transaction->getFailure());
    }
}
