<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Eloquent\Persistence\Reader\Filter;

use DH\Auditor\Blame\BlameContext;
use DH\Auditor\Exception\InvalidArgumentException;
use DH\Auditor\History\BlameOrigin;
use DH\Auditor\Provider\Eloquent\Persistence\Helper\JsonPlatformHelper;
use DH\Auditor\Provider\Eloquent\Persistence\Reader\Query;

/**
 * Keeps the entries made from some origins (see BlameOrigin): a web request of an authenticated user, a console
 * command, a message handler, an AI agent or anything else.
 *
 * Reads the blame JSON column (it needs native JSON support), and the firewall column of the entries written before
 * schema v2 in an upgraded legacy table.
 */
final readonly class BlameOriginFilter implements QueryAwareFilterInterface
{
    private const string LEGACY_FIREWALL = 'blame_user_firewall';

    /**
     * @var list<BlameOrigin>
     */
    private array $origins;

    /**
     * @param BlameOrigin|list<BlameOrigin|string>|string $origins
     */
    public function __construct(array|BlameOrigin|string $origins)
    {
        $list = [];
        foreach (\is_array($origins) ? $origins : [$origins] as $origin) {
            $list[] = $origin instanceof BlameOrigin ? $origin : (BlameOrigin::tryFrom($origin) ?? throw new InvalidArgumentException(\sprintf('Invalid blame origin "%s", allowed values: %s.', $origin, implode(', ', \array_map(static fn (BlameOrigin $case): string => $case->value, BlameOrigin::cases())))));
        }

        if ([] === $list) {
            throw new InvalidArgumentException('A blame origin filter needs at least one origin.');
        }

        $this->origins = array_values(array_unique($list, SORT_REGULAR));
    }

    public function getName(): string
    {
        return Query::BLAME;
    }

    /**
     * @return list<BlameOrigin>
     */
    public function getOrigins(): array
    {
        return $this->origins;
    }

    /**
     * @throws InvalidArgumentException always: the SQL depends on the platform of the query
     */
    public function getSQL(): array
    {
        throw new InvalidArgumentException('BlameOriginFilter needs the query it is added to. Use getSQLForQuery() instead.');
    }

    public function getSQLForQuery(Query $query): array
    {
        [$viaType, $revertOrigin, $firewall] = match (JsonPlatformHelper::jsonPlatform($query->getConnection(), 'Filtering on the blame origin')) {
            JsonPlatformHelper::POSTGRESQL => ["(CAST(blame AS jsonb) -> 'via' ->> 'type')", "(CAST(blame AS jsonb) -> 'via' -> 'data' ->> 'origin')", "(CAST(blame AS jsonb) ->> 'user_firewall')"],
            JsonPlatformHelper::SQLITE => ["json_extract(blame, '$.via.type')", "json_extract(blame, '$.via.data.origin')", "json_extract(blame, '$.user_firewall')"],
            // MySQL and MariaDB: JSON_UNQUOTE() turns a JSON null into the string "null"
            default => ["NULLIF(JSON_UNQUOTE(JSON_EXTRACT(blame, '$.via.type')), 'null')", "NULLIF(JSON_UNQUOTE(JSON_EXTRACT(blame, '$.via.data.origin')), 'null')", "NULLIF(JSON_UNQUOTE(JSON_EXTRACT(blame, '$.user_firewall')), 'null')"],
        };

        if ($query->hasColumn(self::LEGACY_FIREWALL)) {
            // an entry written before schema v2 in an upgraded table has no blame: its firewall is in the legacy
            // column, as Entry::fromArray() reads it
            $firewall = \sprintf('(CASE WHEN blame IS NULL THEN %s ELSE %s END)', self::LEGACY_FIREWALL, $firewall);
        }

        // a revert has the origin of the context it ran in
        $viaType = \sprintf("(CASE WHEN %1\$s = '%2\$s' THEN %3\$s ELSE %1\$s END)", $viaType, BlameContext::REVERT, $revertOrigin);

        $console = BlameOrigin::CONSOLE_CONTEXT;
        $messenger = BlameOrigin::MESSENGER_CONTEXT;
        $agent = BlameOrigin::AGENT_CONTEXT;
        $noContext = \sprintf("(%1\$s IS NULL OR %1\$s NOT IN ('%2\$s', '%3\$s', '%4\$s'))", $viaType, $console, $messenger, $agent);
        $hasFirewall = \sprintf("(%1\$s IS NOT NULL AND %1\$s <> '')", $firewall);

        $conditions = [];
        foreach ($this->origins as $origin) {
            $conditions[] = match ($origin) {
                BlameOrigin::Console => \sprintf("%s = '%s'", $viaType, $console),
                BlameOrigin::Messenger => \sprintf("%s = '%s'", $viaType, $messenger),
                BlameOrigin::Agent => \sprintf("%s = '%s'", $viaType, $agent),
                BlameOrigin::Http => \sprintf('(%s AND %s)', $noContext, $hasFirewall),
                BlameOrigin::System => \sprintf('(%s AND NOT %s)', $noContext, $hasFirewall),
            };
        }

        return ['sql' => '('.implode(' OR ', $conditions).')', 'params' => []];
    }
}
