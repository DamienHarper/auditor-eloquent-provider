<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Eloquent\Tests\Auditing\Event;

use DH\Auditor\Event\LifecycleEvent;
use DH\Auditor\Model\TransactionType;
use DH\Auditor\Provider\Eloquent\Persistence\Reader\Reader;
use DH\Auditor\Provider\Eloquent\Tests\Fixtures\Model\Author;
use DH\Auditor\Provider\Eloquent\Tests\Fixtures\TestTransactionsManager;
use DH\Auditor\Provider\Eloquent\Tests\Traits\Schema\BlogSchemaSetupTrait;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\DatabaseTransactionsManager;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;

/**
 * Changes made inside the test transaction of Laravel's RefreshDatabase and DatabaseTransactions traits, begun
 * without events and never committed.
 *
 * @internal
 */
#[Small]
final class TestTransactionTest extends TestCase
{
    use BlogSchemaSetupTrait;

    public function testAChangeOutsideAnyTransactionOfTheApplicationIsWrittenRightAway(): void
    {
        $before = $this->insertions();

        $written = $this->inTestTransaction(function (): int {
            $this->createAuthor('Auto-commit');

            return $this->insertions();
        });

        $this->assertSame($before + 1, $written);
    }

    public function testATransactionOfTheApplicationIsWrittenWhenItCommits(): void
    {
        $before = $this->insertions();
        $inside = null;

        $written = $this->inTestTransaction(function () use (&$inside): int {
            $this->getDefaultConnection()->transaction(function () use (&$inside): void {
                $this->createAuthor('First');
                $this->getDefaultConnection()->transaction(fn (): Author => $this->createAuthor('Nested'));
                $inside = $this->insertions();
            });

            return $this->insertions();
        });

        $this->assertSame($before, $inside, 'Nothing is written before the transaction of the application commits.');
        $this->assertSame($before + 2, $written);
    }

    public function testATransactionOfTheApplicationRolledBackIsForgotten(): void
    {
        $before = $this->insertions();

        $written = $this->inTestTransaction(function (): int {
            try {
                $this->getDefaultConnection()->transaction(function (): never {
                    $this->createAuthor('Rolled back');

                    throw new \RuntimeException('rollback');
                });
            } catch (\RuntimeException) {
            }

            $this->createAuthor('Kept');

            return $this->insertions();
        });

        $this->assertSame($before + 1, $written);
    }

    public function testAFailedAuditIsThrownWhenTheTransactionOfTheApplicationCommits(): void
    {
        $failure = new \RuntimeException('audit storage down');
        $this->provider->getAuditor()->getEventDispatcher()->addListener(
            LifecycleEvent::class,
            static function () use ($failure): never {
                throw $failure;
            },
            1
        );

        $thrown = $this->inTestTransaction(function (): ?\Throwable {
            try {
                $this->getDefaultConnection()->transaction(fn (): Author => $this->createAuthor('Not audited'));
            } catch (\RuntimeException $runtimeException) {
                return $runtimeException;
            }

            return null;
        });

        $this->assertSame($failure, $thrown);
    }

    public function testTheTestTransactionOfAnotherConnectionChangesNothing(): void
    {
        $before = $this->insertions();
        $connection = $this->getDefaultConnection();
        $manager = new TestTransactionsManager(['other']);
        $manager->begin('other', 1);

        $connection->setTransactionManager($manager);
        $inside = null;

        try {
            $connection->transaction(function () use (&$inside): void {
                $this->createAuthor('In a transaction');
                $inside = $this->insertions();
            });
        } finally {
            $connection->unsetTransactionManager();
        }

        $this->assertSame($before, $inside);
        $this->assertSame($before + 1, $this->insertions());
    }

    public function testAnOrdinaryTransactionManagerChangesNothing(): void
    {
        $before = $this->insertions();
        $connection = $this->getDefaultConnection();
        $connection->setTransactionManager(new DatabaseTransactionsManager());

        $inside = null;

        try {
            $connection->transaction(function () use (&$inside): void {
                $this->createAuthor('In a transaction');
                $inside = $this->insertions();
            });
        } finally {
            $connection->unsetTransactionManager();
        }

        $this->assertSame($before, $inside);
        $this->assertSame($before + 1, $this->insertions());
    }

    /**
     * Runs $test inside a test transaction, begun as RefreshDatabase does, then rolls it back.
     *
     * @template T
     *
     * @param callable(): T $test
     *
     * @return T
     */
    private function inTestTransaction(callable $test): mixed
    {
        $connection = $this->getDefaultConnection();
        $dispatcher = $connection->getEventDispatcher();
        $this->assertInstanceOf(Dispatcher::class, $dispatcher);
        $connection->setTransactionManager(new TestTransactionsManager([$connection->getName()]));
        $connection->unsetEventDispatcher();
        $connection->beginTransaction();
        $connection->setEventDispatcher($dispatcher);

        try {
            return $test();
        } finally {
            $connection->unsetEventDispatcher();
            $connection->rollBack();
            $connection->setEventDispatcher($dispatcher);
            $connection->unsetTransactionManager();
        }
    }

    private function createAuthor(string $fullname): Author
    {
        $author = new Author();
        $author->fullname = $fullname;
        $author->email = mb_strtolower(str_replace([' ', ','], '', $fullname)).'@example.com';
        $author->save();

        return $author;
    }

    private function insertions(): int
    {
        return new Reader($this->provider)->createQuery(Author::class, ['type' => TransactionType::INSERT, 'page_size' => null])->count();
    }
}
