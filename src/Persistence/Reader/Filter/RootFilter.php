<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Eloquent\Persistence\Reader\Filter;

use DH\Auditor\Exception\InvalidArgumentException;
use DH\Auditor\Provider\Eloquent\Persistence\Reader\Query;

/**
 * Keeps the audit entries indexed under an audit root (see #[AuditRoot]), optionally through some paths only.
 */
final readonly class RootFilter implements QueryAwareFilterInterface
{
    /**
     * First SQLite version that compares row values: older ones get the EXISTS form.
     */
    private const string SQLITE_ROW_VALUES_VERSION = '3.15.0';

    /**
     * @param list<string> $paths root paths to keep, all when empty
     */
    public function __construct(
        private string $rootClass,
        private int|string $rootId,
        private array $paths = [],
    ) {}

    public function getName(): string
    {
        return Query::ROOT;
    }

    public function getRootClass(): string
    {
        return $this->rootClass;
    }

    public function getRootId(): string
    {
        return (string) $this->rootId;
    }

    /**
     * @return list<string>
     */
    public function getPaths(): array
    {
        return $this->paths;
    }

    public function getSQL(): array
    {
        throw new InvalidArgumentException('RootFilter needs the query it is added to. Use getSQLForQuery() instead.');
    }

    /**
     * @return array{sql: string, params: array<string, mixed>}
     */
    public function getSQLForQuery(Query $query): array
    {
        $param = 'root_'.$this->hash();
        $table = $query->getTable();

        if (!$this->supportsRowValues($query)) {
            return $this->subquery($query, 'EXISTS (SELECT 1', $param, \sprintf(' AND r.object_id = %1$s.object_id AND r.transaction_id = %1$s.transaction_id)', $table));
        }

        // An uncorrelated subquery: the database reads the index of the root once, instead of once per audit row
        // (SQLite ran the EXISTS form for each row of the audit table).
        return $this->subquery($query, \sprintf('(%1$s.object_id, %1$s.transaction_id) IN (SELECT r.object_id, r.transaction_id', $table), $param, ')');
    }

    /**
     * Returns the SQL expression of the path an entry was indexed under (the first one in alphabetical order when
     * it is indexed under the root through several paths).
     *
     * @return array{sql: string, params: array<string, mixed>}
     */
    public function getRootPathSQL(Query $query): array
    {
        return $this->subquery($query, '(SELECT MIN(r.root_path)', 'root_path_'.$this->hash(), \sprintf(' AND r.object_id = %1$s.object_id AND r.transaction_id = %1$s.transaction_id)', $query->getTable()));
    }

    /**
     * Whether the platform compares row values with IN: (a, b) IN (SELECT x, y …), which SQLite does from 3.15.
     */
    private function supportsRowValues(Query $query): bool
    {
        $connection = $query->getConnection();

        return match ($connection->getDriverName()) {
            'sqlite' => version_compare($connection->getServerVersion(), self::SQLITE_ROW_VALUES_VERSION, '>='),
            'mysql', 'mariadb', 'pgsql' => true,
            default => false,
        };
    }

    private function hash(): string
    {
        // Suffix the parameter names so that several root filters can share a query.
        return hash('xxh32', $this->rootClass."\0".$this->rootId."\0".implode(',', $this->paths));
    }

    /**
     * @return array{sql: string, params: array<string, mixed>}
     */
    private function subquery(Query $query, string $select, string $param, string $end): array
    {
        $table = $query->getTable();
        $sql = \sprintf(
            '%1$s FROM %2$s r WHERE r.root_class = :%3$s_class AND r.root_id = :%3$s_id AND r.audit_table = :%3$s_table%4$s%5$s',
            $select,
            $query->getRootIndexTable(),
            $param,
            [] === $this->paths ? '' : \sprintf(' AND r.root_path IN (:%s_paths)', $param),
            $end,
        );

        $params = [
            $param.'_class' => $this->rootClass,
            $param.'_id' => (string) $this->rootId,
            $param.'_table' => $table,
        ];

        if ([] !== $this->paths) {
            $params[$param.'_paths'] = $this->paths;
        }

        return ['sql' => $sql, 'params' => $params];
    }
}
