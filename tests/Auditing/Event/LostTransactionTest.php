<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Eloquent\Tests\Auditing\Event;

use DH\Auditor\Event\LifecycleEvent;
use DH\Auditor\Provider\Eloquent\Tests\Fixtures\Model\Author;
use DH\Auditor\Provider\Eloquent\Tests\Traits\Schema\BlogSchemaSetupTrait;
use Illuminate\Database\Capsule\Manager;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseTransactionsManager;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Events\TransactionCommitting;
use Illuminate\Events\Dispatcher;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/**
 * A transaction that ends without any event (Laravel fires none when the connection is lost or replaced) leaves its
 * changes to nobody: they were never committed.
 *
 * @internal
 */
#[Small]
final class LostTransactionTest extends TestCase
{
    use BlogSchemaSetupTrait;

    #[TestWith([false], 'the next change is saved on its own')]
    #[TestWith([true], 'the next change is saved in a transaction')]
    public function testTheChangesOfALostTransactionAreForgotten(bool $transactional): void
    {
        $connection = Manager::connection();
        $before = $this->audited();

        $connection->beginTransaction();
        $this->author('lost')->save();
        $this->lose($connection);

        $save = fn (): bool => $this->author('kept')->save();
        $transactional ? $connection->transaction($save) : $save();

        $this->assertNull(Author::query()->where('fullname', 'lost')->first());
        $this->assertSame(['kept'], \array_slice($this->audited(), \count($before)), 'Only the change that was committed is audited.');
    }

    public function testNestedTransactionsAreLostTogether(): void
    {
        $connection = Manager::connection();
        $before = $this->audited();

        $connection->beginTransaction();
        $this->author('lost')->save();
        $connection->beginTransaction();
        $this->author('lost too')->save();
        $this->lose($connection);

        $connection->transaction(function () use ($connection): void {
            $this->author('kept')->save();

            try {
                $connection->transaction(function (): never {
                    $this->author('rolled back')->save();

                    throw new \RuntimeException('Rolled back.');
                });
            } catch (\RuntimeException) {
            }
        });

        $this->assertSame(['kept'], \array_slice($this->audited(), \count($before)));
    }

    /**
     * Without events, a committed transaction cannot be told from a lost one: its changes are written with the next
     * ones, late, rather than forgotten.
     */
    public function testTheChangesOfAConnectionWithoutEventsAreKept(): void
    {
        $connection = Manager::connection();
        $before = $this->audited();

        $connection->unsetEventDispatcher();
        $connection->transaction(fn (): bool => $this->author('silent')->save());

        $this->assertCount(\count($before), $this->audited());

        $this->author('next')->save();

        $this->assertSame(['silent', 'next'], \array_slice($this->audited(), \count($before)));
    }

    public function testAChangeMadeByAListenerOfTheEntriesIsAuditedInTheSameTransaction(): void
    {
        $connection = Manager::connection();
        $before = $this->audited();
        $saved = false;
        $levels = [];
        $this->provider->getAuditor()->getEventDispatcher()->addListener(LifecycleEvent::class, function () use (&$saved, &$levels, $connection): void {
            $levels[] = $connection->transactionLevel();
            if (!$saved) {
                $saved = true;
                $this->author('listener')->save();
            }
        });

        $connection->transaction(fn (): bool => $this->author('first')->save());

        $this->assertSame(['first', 'listener'], \array_slice($this->audited(), \count($before)));
        $this->assertSame([1, 1], $levels);
    }

    /**
     * Laravel runs the after-commit callbacks before it announces the commit: the change of the late listener is still
     * waiting when they save models.
     */
    #[TestWith([false], 'the callback saves a model')]
    #[TestWith([true], 'the callback opens a transaction')]
    public function testAnAfterCommitCallbackDoesNotLoseTheChangeOfAListenerOfTheCommit(bool $transactional): void
    {
        $connection = Manager::connection();
        $connection->setTransactionManager(new DatabaseTransactionsManager());
        $before = $this->audited();
        $saved = false;
        $dispatcher = Model::getEventDispatcher();
        $this->assertInstanceOf(Dispatcher::class, $dispatcher);
        $dispatcher->listen(TransactionCommitting::class, function () use (&$saved): void {
            if (!$saved) {
                $saved = true;
                $this->author('listener')->save();
            }
        });

        $connection->transaction(function () use ($connection, $transactional): void {
            $this->author('first')->save();
            $connection->afterCommit(function () use ($connection, $transactional): void {
                $transactional
                    ? $connection->transaction(fn (): bool => $this->author('callback')->save())
                    : $this->author('callback')->save();
            });
        });

        $this->assertSame(['first', 'listener', 'callback'], \array_slice($this->audited(), \count($before)));
    }

    public function testATransactionLostAfterAFailedCommitIsForgotten(): void
    {
        $connection = Manager::connection();
        $before = $this->audited();
        $dispatcher = Model::getEventDispatcher();
        $this->assertInstanceOf(Dispatcher::class, $dispatcher);
        $fails = true;
        $dispatcher->listen(TransactionCommitting::class, static function () use (&$fails): void {
            if ($fails) {
                $fails = false;

                throw new \RuntimeException('Refused.');
            }
        });

        $connection->beginTransaction();

        try {
            $connection->commit();
            $this->fail('The commit is refused.');
        } catch (\RuntimeException) {
            $connection->rollBack();
        }

        $connection->beginTransaction();
        $this->author('lost')->save();
        $this->lose($connection);
        $this->author('kept')->save();

        $this->assertSame(['kept'], \array_slice($this->audited(), \count($before)));
    }

    /**
     * The listener runs after the one of the auditor: its change is committed with the transaction all the same.
     */
    public function testAChangeMadeByAListenerOfTheCommitIsAudited(): void
    {
        $connection = Manager::connection();
        $before = $this->audited();
        $saved = false;
        $dispatcher = Model::getEventDispatcher();
        $this->assertInstanceOf(Dispatcher::class, $dispatcher);
        $dispatcher->listen(TransactionCommitting::class, function () use (&$saved): void {
            if (!$saved) {
                $saved = true;
                $this->author('listener')->save();
            }
        });

        $connection->transaction(fn (): bool => $this->author('first')->save());

        $this->assertSame(['first', 'listener'], \array_slice($this->audited(), \count($before)));
    }

    private function author(string $name): Author
    {
        $author = new Author();
        $author->fullname = $name;
        $author->email = 'author@example.com';

        return $author;
    }

    /**
     * The server ended the transaction and Laravel replaces the connection: setPdo() sets its level to 0.
     */
    private function lose(Connection $connection): void
    {
        $pdo = $connection->getPdo();
        $pdo->rollBack();
        $connection->setPdo($pdo);
    }

    /**
     * @return list<string> names of the authors inserted, in the order of their entries
     */
    private function audited(): array
    {
        $names = [];
        foreach (Manager::table('authors_audit')->where('type', 'insert')->orderBy('id')->get() as $row) {
            $diffs = json_decode((string) ((array) $row)['diffs'], true, 512, JSON_THROW_ON_ERROR);
            $names[] = $diffs['changes']['fullname']['new'];
        }

        return $names;
    }
}
