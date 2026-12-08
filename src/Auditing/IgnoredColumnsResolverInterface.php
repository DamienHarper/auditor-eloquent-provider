<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Eloquent\Auditing;

use Illuminate\Database\Eloquent\Model;

/**
 * Decides at runtime, for a given model, which of its attributes are not audited.
 *
 * The returned attributes are ignored on top of the static configuration (global and per-entity
 * "ignored_columns", #[Ignore] attributes, "audited_columns"): a resolver can only ignore more attributes,
 * never audit an attribute that the configuration ignores.
 *
 * Any callable with the same signature can be used instead of a class implementing this interface.
 */
interface IgnoredColumnsResolverInterface
{
    /**
     * @param Model $model the audited model, as it is when its audit entries are built (when the database
     *                     transaction commits, or right after the change in auto-commit mode)
     *
     * @return list<string> names of the attributes of $model that must not be audited
     */
    public function __invoke(Model $model): array;
}
