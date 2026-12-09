<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Eloquent\Persistence\Reader\Filter;

use DH\Auditor\Exception\InvalidArgumentException;
use DH\Auditor\Provider\Eloquent\Persistence\Reader\Query;

/**
 * Keeps the entries before (or after) a position of the history of a root (see RootQuery): created_at, then
 * transaction id (a null one compares as an empty string; in an upgraded legacy table, the entries written before
 * schema v2 compare by their transaction_hash), then id, all descending.
 *
 * @internal used by RootQuery
 */
final readonly class CursorFilter implements QueryAwareFilterInterface
{
    /**
     * Keeps every entry of the position's transaction.
     */
    public const string TIE_ALL = 'all';

    /**
     * Keeps the entries of the position's transaction whose id is before (or after) the position's.
     */
    public const string TIE_ID = 'id';

    /**
     * Keeps none of the entries of the position's transaction.
     */
    public const string TIE_NONE = 'none';

    /**
     * @param string $createdAt raw created_at value, as the database returns it
     */
    public function __construct(
        private string $createdAt,
        private string $transactionId,
        private string $tie,
        private int $id = 0,
        private bool $before = true,
    ) {
        if (!\in_array($tie, [self::TIE_ALL, self::TIE_ID, self::TIE_NONE], true)) {
            throw new InvalidArgumentException(\sprintf('Invalid cursor tie mode "%s".', $tie));
        }
    }

    public function getName(): string
    {
        return Query::CURSOR;
    }

    public function getSQL(): array
    {
        return $this->build(Query::TRANSACTION_ID);
    }

    public function getSQLForQuery(Query $query): array
    {
        return $this->build($query->getTransactionExpression());
    }

    /**
     * @return array{sql: string, params: array<string, int|string>}
     */
    private function build(string $transactionId): array
    {
        $param = 'cursor_'.($this->before ? 'before' : 'after');
        $operator = $this->before ? '<' : '>';

        $tie = match ($this->tie) {
            self::TIE_ALL => '1 = 1',
            self::TIE_ID => \sprintf('id %s :%s_id', $operator, $param),
            default => '1 = 0',
        };

        $sql = \sprintf(
            "(created_at %1\$s :%2\$s_date OR (created_at = :%2\$s_date AND (COALESCE(%4\$s, '') %1\$s :%2\$s_tx OR (COALESCE(%4\$s, '') = :%2\$s_tx AND %3\$s))))",
            $operator,
            $param,
            $tie,
            $transactionId,
        );

        $params = [
            $param.'_date' => $this->createdAt,
            $param.'_tx' => $this->transactionId,
        ];

        if (self::TIE_ID === $this->tie) {
            $params[$param.'_id'] = $this->id;
        }

        return ['sql' => $sql, 'params' => $params];
    }
}
