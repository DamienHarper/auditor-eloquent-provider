<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Eloquent\Auditing\DirectQuery;

/**
 * A direct UPDATE or DELETE statement whose changes cannot be audited was refused (`direct_queries: 'audit'` with
 * `direct_queries_unsupported: 'throw'`): nothing it changed is committed.
 *
 * Thrown as it is when the statement alone tells it, before anything is read. When its rows tell it, Laravel wraps it,
 * as any exception of a statement: it is the previous exception of a QueryException.
 */
final class UnauditableQueryException extends \RuntimeException
{
    /**
     * @param list<class-string> $entities audited models stored in the table the statement writes to
     */
    public function __construct(
        public readonly string $table,
        public readonly array $entities,
        public readonly string $reason,
    ) {
        parent::__construct(\sprintf(
            'The changes of a direct statement on "%s" (%s) cannot be audited: %s. Run it with auditing disabled for these models, or set "direct_queries_unsupported" to "log" to run such statements without audit.',
            $table,
            implode(', ', $entities),
            $reason,
        ));
    }
}
