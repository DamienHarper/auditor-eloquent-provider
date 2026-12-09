<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Eloquent\Persistence\Reader\Filter;

use DH\Auditor\Provider\Eloquent\Persistence\Reader\Query;

/**
 * A filter whose SQL depends on the query it is added to (its audit table, its connection or the audit root index
 * table).
 */
interface QueryAwareFilterInterface extends FilterInterface
{
    /**
     * Returns the SQL fragment and the named bindings of the filter in $query.
     *
     * @return array{sql: string, params: array<string, mixed>}
     */
    public function getSQLForQuery(Query $query): array;
}
