<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Eloquent\Persistence\Reader\Filter;

use DH\Auditor\Exception\InvalidArgumentException;
use DH\Auditor\Provider\Eloquent\Persistence\Helper\JsonPlatformHelper;
use DH\Auditor\Provider\Eloquent\Persistence\Reader\Query;

/**
 * Keeps the entries made while a user impersonated another one: those whose blame has an `impersonator` key, or,
 * given an id, those of that impersonator.
 *
 * Reads the blame JSON column of schema v2 tables: it needs native JSON support.
 */
final readonly class ImpersonatorFilter implements QueryAwareFilterInterface
{
    /**
     * @param null|string $impersonatorId identifier of the impersonator; null for any impersonator
     */
    public function __construct(private ?string $impersonatorId = null)
    {
        if ('' === $impersonatorId) {
            throw new InvalidArgumentException('The identifier of an impersonator cannot be empty.');
        }
    }

    public function getName(): string
    {
        return Query::BLAME;
    }

    public function getImpersonatorId(): ?string
    {
        return $this->impersonatorId;
    }

    /**
     * @throws InvalidArgumentException always: the SQL depends on the platform of the query
     */
    public function getSQL(): array
    {
        throw new InvalidArgumentException('ImpersonatorFilter needs the query it is added to. Use getSQLForQuery() instead.');
    }

    public function getSQLForQuery(Query $query): array
    {
        [$isObject, $id] = match (JsonPlatformHelper::jsonPlatform($query->getConnection(), 'Filtering on the impersonator')) {
            JsonPlatformHelper::POSTGRESQL => ["jsonb_typeof(CAST(blame AS jsonb) -> 'impersonator') = 'object'", "(CAST(blame AS jsonb) -> 'impersonator' ->> 'id')"],
            JsonPlatformHelper::SQLITE => ["json_type(blame, '$.impersonator') = 'object'", "json_extract(blame, '$.impersonator.id')"],
            // MySQL and MariaDB: JSON_UNQUOTE() turns a JSON null into the string "null"
            default => ["JSON_TYPE(JSON_EXTRACT(blame, '$.impersonator')) = 'OBJECT'", "NULLIF(JSON_UNQUOTE(JSON_EXTRACT(blame, '$.impersonator.id')), 'null')"],
        };

        if (null === $this->impersonatorId) {
            return ['sql' => '('.$isObject.')', 'params' => []];
        }

        // one parameter per identifier: several filters of a query do not overwrite each other's value
        $parameter = 'impersonator_'.bin2hex($this->impersonatorId);

        return ['sql' => \sprintf('(%s AND %s = :%s)', $isObject, $id, $parameter), 'params' => [$parameter => $this->impersonatorId]];
    }
}
