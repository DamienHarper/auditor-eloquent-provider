<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Eloquent\Persistence\Reader\Filter;

use DH\Auditor\Exception\InvalidArgumentException;
use DH\Auditor\Provider\Eloquent\Persistence\Reader\Query;

/**
 * Keeps the entries of one transaction, whatever the schema of the audit table: transaction_id, or the legacy
 * transaction_hash of the entries written before schema v2 in an upgraded table (see Query::getTransactionExpression()).
 *
 * @internal used by Reader::find()
 */
final readonly class TransactionIdFilter implements QueryAwareFilterInterface
{
    public function __construct(private string $transactionId) {}

    public function getName(): string
    {
        return Query::TRANSACTION_ID;
    }

    /**
     * @throws InvalidArgumentException always: the SQL depends on the columns of the audit table
     */
    public function getSQL(): array
    {
        throw new InvalidArgumentException('TransactionIdFilter needs the query it is added to. Use getSQLForQuery() instead.');
    }

    /**
     * @return array{sql: string, params: array<string, string>}
     */
    public function getSQLForQuery(Query $query): array
    {
        return [
            'sql' => $query->getTransactionExpression().' = :transaction_id_criteria',
            'params' => ['transaction_id_criteria' => $this->transactionId],
        ];
    }
}
