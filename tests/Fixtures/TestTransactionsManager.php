<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Eloquent\Tests\Fixtures;

use Illuminate\Database\DatabaseTransactionRecord;
use Illuminate\Database\DatabaseTransactionsManager;
use Illuminate\Support\Collection;

/**
 * The transaction manager that Laravel's RefreshDatabase and DatabaseTransactions traits give the connections they
 * wrap in a test transaction (Illuminate\Foundation\Testing\DatabaseTransactionsManager), without laravel/framework.
 */
final class TestTransactionsManager extends DatabaseTransactionsManager
{
    /**
     * @param list<string> $connectionsTransacting
     */
    public function __construct(private readonly array $connectionsTransacting)
    {
        parent::__construct();
    }

    /**
     * @return Collection<int, DatabaseTransactionRecord>
     */
    public function callbackApplicableTransactions(): Collection
    {
        return $this->pendingTransactions->skip(\count($this->connectionsTransacting))->values();
    }

    public function afterCommitCallbacksShouldBeExecuted($level)
    {
        return 1 === $level;
    }
}
