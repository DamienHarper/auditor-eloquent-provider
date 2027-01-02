<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Eloquent\Persistence\Reader;

use DH\Auditor\Exception\InvalidArgumentException;
use DH\Auditor\Model\Entry;
use DH\Auditor\Provider\Eloquent\Persistence\Reader\Filter\FilterInterface;
use DH\Auditor\Provider\Eloquent\Persistence\Reader\Filter\NullFilter;
use DH\Auditor\Provider\Eloquent\Persistence\Reader\Filter\QueryAwareFilterInterface;
use DH\Auditor\Provider\Eloquent\Persistence\Reader\Filter\RootFilter;
use DH\Auditor\Provider\Eloquent\Persistence\Reader\Filter\SimpleFilter;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;

final class Query
{
    public const string TYPE = 'type';

    public const string CREATED_AT = 'created_at';

    public const string TRANSACTION_ID = 'transaction_id';

    #[\Deprecated(message: 'Use TRANSACTION_ID instead')]
    public const string TRANSACTION_HASH = 'transaction_id';

    /**
     * Legacy column of the entries written before schema v2 (see SchemaManager::updateAuditTable()).
     */
    public const string LEGACY_TRANSACTION_HASH = 'transaction_hash';

    public const string OBJECT_ID = 'object_id';

    public const string USER_ID = 'blame_id';

    public const string ID = 'id';

    public const string DISCRIMINATOR = 'discriminator';

    public const string JSON = 'json';

    /**
     * Name of the filters on the audit root index (see RootFilter).
     */
    public const string ROOT = 'root';

    /**
     * Name of the filters on the content of the diffs column (see ChangedFieldFilter).
     */
    public const string DIFFS = 'diffs';

    /**
     * Name of the filters on the content of the blame column (see BlameOriginFilter, ImpersonatorFilter).
     */
    public const string BLAME = 'blame';

    /**
     * Name of the keyset filters of the history of a root (see CursorFilter, RootQuery).
     */
    public const string CURSOR = 'cursor';

    public const int PAGE_SIZE = 50;

    /**
     * On one audit table that is not being upgraded, pages of transactions ending within the first
     * WALK_MAX_TRANSACTIONS are read by walking the created_at index (walkTransactions()), the deeper ones by grouping
     * the table: the walk grows with the depth of the page, the grouped read does not.
     */
    private const int WALK_MAX_TRANSACTIONS = 10_000;

    /**
     * Entries the filters keep that a walk reads at most before it gives up for a grouped read (pages of very large
     * transactions).
     */
    private const int WALK_MAX_ROWS = 50_000;

    private const int WALK_FIRST_BATCH = 500;

    private const int WALK_MAX_BATCH = 20_000;

    /**
     * Rows iterate() reads per statement when it pages by keyset. MySQL and PostgreSQL send a whole result set to
     * PHP before the first row is read: an export of 1,000,000 entries in one statement took 730 MB (MySQL) to 1 GB
     * (PostgreSQL) of memory with the Doctrine provider, about 5 MB by batches of 1,000, in the same time.
     */
    private const int ITERATE_BATCH = 1_000;

    /** @var array<string, FilterInterface[]> */
    private array $filters = [];

    /**
     * Groups of filters added through constrain(), each ANDed with the filters of the query.
     *
     * @var list<array<string, FilterInterface[]>>
     */
    private array $constraints = [];

    /** @var array<string, string> */
    private array $orderBy = [];

    private int $offset = 0;

    private int $limit = 0;

    private readonly \DateTimeZone $timezone;

    private string $rootIndexTable = 'audit_root';

    /**
     * FQCN of the audited model, written in the "entity" of the entries (see Entry::$entity) when set.
     */
    private ?string $entity = null;

    /**
     * Whether a null transaction id sorts as an empty string, like the cursors of RootQuery (by default, PostgreSQL
     * sorts nulls first in descending order, MySQL and SQLite last).
     */
    private bool $nullTransactionIdAsEmpty = false;

    /**
     * Columns of the audit table, read from the schema once.
     *
     * @var null|list<string>
     */
    private ?array $columns = null;

    public function __construct(
        private readonly string $table,
        private readonly Connection $connection,
        string $timezone
    ) {
        $this->timezone = new \DateTimeZone($timezone);

        foreach ($this->getSupportedFilters() as $filterName) {
            $this->filters[$filterName] = [];
        }
    }

    /**
     * @return array<Entry>
     */
    public function execute(): array
    {
        $builder = $this->buildQueryBuilder();
        $rows = $builder->get()->toArray();
        $result = [];

        foreach ($rows as $row) {
            $row = (array) $row;
            if (null !== $this->entity) {
                $row['entity'] = $this->entity;
            }

            if (isset($row['created_at']) && \is_string($row['created_at'])) {
                $row['created_at'] = new \DateTimeImmutable($row['created_at'], $this->timezone);
            }

            $result[] = Entry::fromArray($row);
        }

        return $result;
    }

    /**
     * Yields the raw rows of the entries, one at a time, without loading the whole result in memory (exports).
     *
     * The "created_at" value is the raw string the database returns: convert it before Entry::fromArray().
     *
     * When the order ends with the id (the default order of the reader does), the rows are read by batches of
     * ITERATE_BATCH, each one starting after the last row of the previous batch, so that memory does not grow with
     * the number of rows (on SQLite, MySQL, MariaDB and PostgreSQL). Each batch is a statement of its own: outside a
     * transaction, rows written while the iteration runs are read when they sort after the last row read. Any other
     * order is read in one statement.
     *
     * @return \Generator<int, array<string, mixed>>
     */
    public function iterate(): \Generator
    {
        $keyset = $this->keysetColumns();
        if (null === $keyset) {
            foreach ($this->buildQueryBuilder()->cursor() as $row) {
                /** @var array<string, mixed> $values */
                $values = (array) $row;

                yield $values;
            }

            return;
        }

        $remaining = 0 < $this->limit ? $this->limit : PHP_INT_MAX;
        $last = null;
        $key = 0;
        while (0 < $remaining) {
            $batch = min(self::ITERATE_BATCH, $remaining);
            $builder = $this->buildQueryBuilder()->limit($batch)->offset(null === $last ? $this->offset : 0);
            if (null !== $last) {
                $this->afterRow($builder, $keyset, $last);
            }

            /** @var list<array<string, mixed>> $rows */
            $rows = \array_map(static fn (mixed $row): array => (array) $row, $builder->get()->all());
            foreach ($rows as $row) {
                yield $key++ => $row;
            }

            if (\count($rows) < $batch) {
                return;
            }

            $remaining -= $batch;
            $last = $rows[$batch - 1];
        }
    }

    public function count(): int
    {
        // all the matching entries, whatever page the query reads (as the Doctrine provider counts them)
        $builder = $this->buildQueryBuilder()->cloneWithout(['limit', 'offset', 'orders']);

        return (int) $builder->count('id');
    }

    /**
     * Returns a page of the transactions (actions) the query reads, most recent first: the filters of the query apply,
     * its order and limit do not.
     *
     * @return list<TransactionSummary>
     */
    public function transactions(int $limit, int $offset = 0): array
    {
        return self::transactionsOf([$this], $limit, $offset);
    }

    /**
     * Returns the transactions that come after $after in the order of transactions(), most recent first: the next
     * page of a list read by cursor ("older actions"), without offset. The walk starts at $after, so that a page is as
     * fast at any depth as the first one (an offset beyond WALK_MAX_TRANSACTIONS groups the whole table).
     *
     * The cursor stands where $after was listed: at its date (createdAt), then its transaction id (or its entry id, for
     * an entry without transaction id). A transaction written or pruned since $after was read does not move it.
     *
     * @return list<TransactionSummary>
     */
    public function transactionsAfter(TransactionSummary $after, int $limit): array
    {
        if (1 > $limit) {
            throw new InvalidArgumentException('The page size must be at least 1.');
        }

        if (null === $after->transactionId && null !== $after->table && $after->table !== $this->table) {
            throw new InvalidArgumentException(\sprintf('The cursor is an entry of "%s", not of "%s".', $after->table, $this->table));
        }

        $cursor = [$this->rawDateOf($after), $after->transactionId ?? '', null === $after->transactionId ? ($after->entryId ?? 0) : 0];
        if (!$this->isBeingUpgraded()) {
            $walked = $this->walkTransactionsAfter($cursor, $limit);
            if (null !== $walked) {
                return $walked;
            }
        }

        $column = $this->transactionColumn();
        $rows = $this->buildTransactionQueryBuilder()
            ->selectRaw($this->transactionSelect().', MAX(created_at) AS last_at, COUNT(*) AS entries')
            // entry_table grouped too: MySQL does not see that it depends on a grouped COALESCE() (upgraded table)
            ->groupByRaw(implode(', ', [$column, $this->entryIdExpression(), $this->entryTableExpression()]))
            // aggregates of the grouped expressions: neither MySQL nor PostgreSQL match the expressions themselves here
            ->havingRaw(
                \sprintf("MAX(created_at) < ? OR (MAX(created_at) = ? AND (COALESCE(MAX(%1\$s), '') < ? OR (COALESCE(MAX(%1\$s), '') = ? AND COALESCE(MAX(%2\$s), 0) < ?)))", $column, $this->entryIdExpression()),
                [$cursor[0], $cursor[0], $cursor[1], $cursor[1], $cursor[2]],
            )
            ->orderByRaw('MAX(created_at) DESC')
            ->orderByRaw(\sprintf("COALESCE(MAX(%s), '') DESC", $column))
            ->orderByRaw('entry_id DESC')
            ->limit($limit)
            ->get()
        ;

        $summaries = [];
        foreach ($rows as $row) {
            $row = (array) $row;
            $lastAt = $row['last_at'] ?? null;
            \assert(\is_string($lastAt));
            $summaries[] = new TransactionSummary(
                \is_scalar($row['tx'] ?? null) ? (string) $row['tx'] : null,
                is_numeric($row['entry_id'] ?? null) ? (int) $row['entry_id'] : null,
                \is_string($row['entry_table'] ?? null) ? $row['entry_table'] : null,
                new \DateTimeImmutable($lastAt, $this->timezone),
                is_numeric($row['entries'] ?? null) ? (int) $row['entries'] : 0,
            );
        }

        return $summaries;
    }

    /**
     * Number of transactions (actions) the query reads.
     */
    public function countTransactions(): int
    {
        return self::countTransactionsOf([$this]);
    }

    /**
     * Number of transactions (actions) the query reads, by day of their entries ("Y-m-d" as stored, days in ascending
     * order, the days without any left out): a transaction whose entries span midnight counts on each of its days.
     *
     * @return array<string, int>
     */
    public function countTransactionsByDay(): array
    {
        $column = $this->transactionColumn();
        $rows = $this->buildTransactionQueryBuilder()
            ->selectRaw(\sprintf('DATE(%2$s) AS day, COUNT(DISTINCT %1$s) + SUM(CASE WHEN %1$s IS NULL THEN 1 ELSE 0 END) AS actions', $column, self::CREATED_AT))
            ->groupByRaw(\sprintf('DATE(%s)', self::CREATED_AT))
            ->orderByRaw(\sprintf('DATE(%s) ASC', self::CREATED_AT))
            ->get()
        ;

        $counts = [];
        foreach ($rows as $row) {
            $row = (array) $row;
            if (\is_scalar($row['day'] ?? null) && is_numeric($row['actions'] ?? null)) {
                $counts[(string) $row['day']] = (int) $row['actions'];
            }
        }

        return $counts;
    }

    /**
     * Returns a page of the transactions read by several queries, each on its own audit table, most recent first: a
     * transaction that wrote in several tables is one transaction, dated by its most recent entry.
     *
     * Transactions are ordered by the date of their most recent entry, then by transaction id (both descending); the
     * entries without transaction id come after the others of the same instant. The queries of one connection are
     * read in one statement; with several connections, each one is read for $offset + $limit transactions.
     *
     * @param list<Query> $queries
     *
     * @return list<TransactionSummary>
     */
    public static function transactionsOf(array $queries, int $limit, int $offset = 0): array
    {
        if (1 > $limit) {
            throw new InvalidArgumentException('The page size must be at least 1.');
        }

        if (0 > $offset) {
            throw new InvalidArgumentException('Offset cannot be negative.');
        }

        $groups = self::byConnection($queries);
        if ([] === $groups) {
            return [];
        }

        if (1 === \count($groups)) {
            return self::readTransactions($groups[0], $limit, $offset);
        }

        /** @var array<string, TransactionSummary> $summaries */
        $summaries = [];
        foreach ($groups as $group) {
            foreach (self::readTransactions($group, $offset + $limit, 0) as $summary) {
                $known = $summaries[$summary->key()] ?? null;
                $summaries[$summary->key()] = null === $known ? $summary : new TransactionSummary(
                    $summary->transactionId,
                    $summary->entryId,
                    $summary->table,
                    max($known->createdAt, $summary->createdAt),
                    $known->entries + $summary->entries,
                );
            }
        }

        $summaries = array_values($summaries);
        usort($summaries, static fn (TransactionSummary $a, TransactionSummary $b): int => self::transactionSortKey($b) <=> self::transactionSortKey($a));

        return \array_slice($summaries, $offset, $limit);
    }

    /**
     * Number of transactions read by several queries, each on its own audit table: a transaction that wrote in several
     * tables of one connection is counted once (one that wrote in the audit tables of two connections, twice).
     *
     * @param list<Query> $queries
     */
    public static function countTransactionsOf(array $queries): int
    {
        $count = 0;
        foreach (self::byConnection($queries) as $group) {
            if (1 === \count($group)) {
                // the entries without transaction id, each a transaction of its own, are counted apart
                $column = $group[0]->transactionColumn();
                $distinct = ((array) $group[0]->buildTransactionQueryBuilder()->selectRaw(\sprintf('COUNT(DISTINCT %s) AS aggregate', $column))->first())['aggregate'] ?? 0;
                $alone = $group[0]->buildTransactionQueryBuilder()->whereRaw(\sprintf('%s IS NULL', $column))->count();
                $result = (is_numeric($distinct) ? (int) $distinct : 0) + $alone;
            } else {
                $union = self::union($group, static fn (Query $query): Builder => $query->buildTransactionQueryBuilder()->selectRaw($query->transactionSelect())->distinct(), false);
                $result = $group[0]->connection->query()->fromSub($union, 'u')->count();
            }

            $count += $result;
        }

        return $count;
    }

    /**
     * Number of transactions read by several queries, each on its own audit table, by day of their entries ("Y-m-d" as
     * stored, days in ascending order, the days without any left out): a transaction that wrote in several tables of
     * one connection is counted once a day (one that wrote in the audit tables of two connections, twice), one whose
     * entries span midnight on each of its days.
     *
     * @param list<Query> $queries
     *
     * @return array<string, int>
     */
    public static function countTransactionsByDayOf(array $queries): array
    {
        $counts = [];
        foreach (self::byConnection($queries) as $group) {
            if (1 === \count($group)) {
                $rows = $group[0]->countTransactionsByDay();
            } else {
                $union = self::union($group, static fn (Query $query): Builder => $query->buildTransactionQueryBuilder()
                    ->selectRaw(\sprintf('%s, DATE(%s) AS day', $query->transactionSelect(), self::CREATED_AT))
                    ->distinct(), false);
                $rows = [];
                foreach ($group[0]->connection->query()->fromSub($union, 'u')->selectRaw('day, COUNT(*) AS actions')->groupBy('day')->orderBy('day')->get() as $row) {
                    $row = (array) $row;
                    if (\is_scalar($row['day'] ?? null) && is_numeric($row['actions'] ?? null)) {
                        $rows[(string) $row['day']] = (int) $row['actions'];
                    }
                }
            }

            foreach ($rows as $day => $actions) {
                $counts[$day] = ($counts[$day] ?? 0) + $actions;
            }
        }

        ksort($counts);

        return $counts;
    }

    public function addFilter(FilterInterface $filter): self
    {
        $this->checkFilter($filter->getName());
        $this->filters[$filter->getName()][] = $filter;

        return $this;
    }

    /**
     * Runs a callable that adds filters to the query, and keeps the filters it adds apart: they restrict what the query
     * reads whatever its other filters (a SimpleFilter on a column the query already filters is ANDed with them, not
     * merged into one IN clause), and resetQueryPart('filters') keeps them. The reader applies the read scope this way.
     *
     * @param callable(self): void $constraint
     */
    public function constrain(callable $constraint): self
    {
        // the filters themselves are held, not only their ids: a filter the callable drops would otherwise be freed,
        // and one it adds could take its id
        $before = [];
        foreach ($this->filters as $filters) {
            foreach ($filters as $filter) {
                $before[spl_object_id($filter)] = $filter;
            }
        }

        // the callable sees the filters of the query; those it adds are moved apart
        $constraint($this);

        $added = array_fill_keys($this->getSupportedFilters(), []);
        foreach ($this->filters as $name => $filters) {
            foreach ($filters as $filter) {
                if (!isset($before[spl_object_id($filter)])) {
                    $added[$name][] = $filter;
                }
            }

            $this->filters[$name] = array_values(array_filter($filters, static fn (FilterInterface $filter): bool => isset($before[spl_object_id($filter)])));
        }

        $this->constraints[] = $added;

        return $this;
    }

    public function addOrderBy(string $field, string $direction = 'DESC'): self
    {
        $this->checkFilter($field);

        if (!\in_array($direction, ['ASC', 'DESC'], true)) {
            throw new InvalidArgumentException('Invalid sort direction, allowed value: ASC, DESC');
        }

        $this->orderBy[$field] = $direction;

        return $this;
    }

    public function getTable(): string
    {
        return $this->table;
    }

    public function setRootIndexTable(string $rootIndexTable): self
    {
        $this->rootIndexTable = $rootIndexTable;

        return $this;
    }

    public function getRootIndexTable(): string
    {
        return $this->rootIndexTable;
    }

    /**
     * Sets the FQCN of the audited model, written in the "entity" of the entries.
     */
    public function setEntity(?string $entity): self
    {
        $this->entity = $entity;

        return $this;
    }

    /**
     * Sorts a null transaction id as an empty string, on every platform; in an upgraded legacy table, the entries
     * written before schema v2 sort by their transaction_hash, as Entry::fromArray() reads it.
     *
     * @internal used by RootQuery
     */
    public function sortNullTransactionIdAsEmpty(): self
    {
        $this->nullTransactionIdAsEmpty = true;

        return $this;
    }

    public function resetOrderBy(): self
    {
        return $this->resetQueryPart('orderBy');
    }

    public function resetQueryPart(string $part): self
    {
        $allowedParts = ['orderBy', 'limit', 'filters'];

        if (!\in_array($part, $allowedParts, true)) {
            throw new InvalidArgumentException(\sprintf('Invalid query part "%s", allowed parts: %s.', $part, implode(', ', $allowedParts)));
        }

        match ($part) {
            'orderBy' => $this->orderBy = [],
            'limit' => [$this->limit, $this->offset] = [0, 0],
            'filters' => $this->filters = array_fill_keys($this->getSupportedFilters(), []),
        };

        return $this;
    }

    /**
     * Whether the audit table has a column (for instance a legacy column kept by SchemaManager::updateAuditTable()).
     */
    public function hasColumn(string $column): bool
    {
        return \in_array($column, $this->columns(), true);
    }

    /**
     * Column of the transaction ids of the audit table (Query::TRANSACTION_ID), or Query::LEGACY_TRANSACTION_HASH in a
     * legacy table not upgraded yet: the filter to read the entries of transactions.
     */
    public function getTransactionColumn(): string
    {
        return \in_array(self::TRANSACTION_ID, $this->columns(), true) ? self::TRANSACTION_ID : self::LEGACY_TRANSACTION_HASH;
    }

    /**
     * SQL expression of the transaction id of an entry: transaction_id, or the legacy transaction_hash of the entries
     * written before schema v2 in an upgraded table, as in Entry::fromArray().
     */
    public function getTransactionExpression(): string
    {
        return $this->transactionColumn();
    }

    /**
     * Entries of transactions read by the query (its filters kept), most recent first: in an upgraded legacy table,
     * the entries written before schema v2 stand for their transaction by their transaction_hash, as in
     * Entry::fromArray().
     *
     * @param list<string> $transactionIds ids of TransactionSummary
     * @param int          $limit          entries read at most, 0 for no limit
     *
     * @return list<Entry>
     */
    public function transactionEntries(array $transactionIds, int $limit = 0): array
    {
        if ([] === $transactionIds) {
            return [];
        }

        $query = (clone $this)
            ->resetOrderBy()
            ->addOrderBy(self::CREATED_AT, 'DESC')
            ->addOrderBy(self::ID, 'DESC')
            ->limit($limit)
        ;
        $column = $this->getTransactionColumn();
        $entries = (clone $query)->constrain(static fn (self $query): self => $query->addFilter(new SimpleFilter($column, $transactionIds)))->execute();
        if (!$this->isBeingUpgraded()) {
            return $entries;
        }

        $legacy = (clone $query)
            ->constrain(static fn (self $query): self => $query
                ->addFilter(new SimpleFilter(self::LEGACY_TRANSACTION_HASH, $transactionIds))
                ->addFilter(new NullFilter(self::TRANSACTION_ID)))
            ->execute()
        ;
        $entries = [...$entries, ...$legacy];
        usort($entries, static fn (Entry $a, Entry $b): int => [$b->createdAt, $b->id] <=> [$a->createdAt, $a->id]);

        return 0 < $limit ? \array_slice($entries, 0, $limit) : $entries;
    }

    public function getConnection(): Connection
    {
        return $this->connection;
    }

    public function getTimezone(): \DateTimeZone
    {
        return $this->timezone;
    }

    public function limit(int $limit, int $offset = 0): self
    {
        if (0 > $limit) {
            throw new InvalidArgumentException('Limit cannot be negative.');
        }

        if (0 > $offset) {
            throw new InvalidArgumentException('Offset cannot be negative.');
        }

        $this->limit = $limit;
        $this->offset = $offset;

        return $this;
    }

    /**
     * @return array<string>
     */
    public function getSupportedFilters(): array
    {
        return [self::ID, self::TYPE, self::OBJECT_ID, self::DISCRIMINATOR, self::TRANSACTION_ID, self::LEGACY_TRANSACTION_HASH, self::USER_ID, self::CREATED_AT, self::JSON, self::ROOT, self::DIFFS, self::BLAME, self::CURSOR];
    }

    /**
     * Filters of the query, without those added through constrain().
     *
     * @return array<string, FilterInterface[]>
     */
    public function getFilters(): array
    {
        return $this->filters;
    }

    /**
     * @return array<string, string>
     */
    public function getOrderBy(): array
    {
        return $this->orderBy;
    }

    /**
     * @return array<int>
     */
    public function getLimit(): array
    {
        return [$this->limit, $this->offset];
    }

    private function buildQueryBuilder(): Builder
    {
        $builder = $this->connection->table($this->table);

        // the root filter of the query (the root of a history), or else of a constraint (a read scope)
        $rootFilter = $this->filters[self::ROOT][0] ?? array_find($this->constraints, static fn (array $filters): bool => [] !== $filters[self::ROOT])[self::ROOT][0] ?? null;
        if ($rootFilter instanceof RootFilter) {
            // the path the entries were indexed under (see Entry::$rootPath)
            $rootPath = $rootFilter->getRootPathSQL($this);
            [$sql, $bindings] = $this->positional($rootPath['sql'], $rootPath['params']);
            $builder->select($this->table.'.*')->selectRaw($sql.' AS root_path', $bindings);
        }

        $builder = $this->buildWhere($builder);
        $builder = $this->buildOrderBy($builder);

        return $this->buildLimit($builder);
    }

    private function buildWhere(Builder $builder): Builder
    {
        foreach ([$this->filters, ...$this->constraints] as $group) {
            $this->applyFilters($builder, $group);
        }

        return $builder;
    }

    /**
     * @param array<string, FilterInterface[]> $group
     */
    private function applyFilters(Builder $builder, array $group): void
    {
        foreach ($group as $rawFilters) {
            if ([] === $rawFilters) {
                continue;
            }

            // Group by class
            $grouped = [];
            foreach ($rawFilters as $filter) {
                $grouped[$filter::class][] = $filter;
            }

            foreach ($grouped as $class => $filters) {
                if (SimpleFilter::class === $class) {
                    // Merge multiple SimpleFilters for the same column into one IN / = clause
                    $this->applyFilter($builder, $this->mergeSimpleFilters($filters)->getSQL());

                    continue;
                }

                foreach ($filters as $filter) {
                    $this->applyFilter($builder, $filter instanceof QueryAwareFilterInterface ? $filter->getSQLForQuery($this) : $filter->getSQL());
                }
            }
        }
    }

    /**
     * @param array{sql: string, params: array<string, mixed>} $data
     */
    private function applyFilter(Builder $builder, array $data): void
    {
        [$sql, $bindings] = $this->positional($data['sql'], $data['params']);
        $builder->whereRaw($sql, $bindings);
    }

    /**
     * Converts the named placeholders (:name) of a SQL fragment to positional ones (?) for Illuminate; an array
     * parameter is expanded to one placeholder per value.
     *
     * @param array<string, mixed> $params
     *
     * @return array{0: string, 1: list<mixed>}
     */
    private function positional(string $sql, array $params): array
    {
        if ([] === $params) {
            return [$sql, []];
        }

        $positional = [];
        $sql = preg_replace_callback('/:(\w+)/', static function (array $matches) use ($params, &$positional): string {
            $key = $matches[1];
            if (\array_key_exists($key, $params)) {
                if (\is_array($params[$key])) {
                    $positional = array_merge($positional, array_values($params[$key]));

                    return implode(', ', array_fill(0, \count($params[$key]), '?'));
                }

                $positional[] = $params[$key];
            }

            return '?';
        }, $sql) ?? $sql;

        return [$sql, $positional];
    }

    private function buildOrderBy(Builder $builder): Builder
    {
        foreach ($this->orderBy as $field => $direction) {
            if (self::TRANSACTION_ID === $field && $this->nullTransactionIdAsEmpty) {
                $builder->orderByRaw(\sprintf("COALESCE(%s, '') %s", $this->transactionColumn(), $direction));

                continue;
            }

            $builder->orderBy($field, $direction);
        }

        return $builder;
    }

    private function buildLimit(Builder $builder): Builder
    {
        if (0 < $this->limit) {
            $builder->limit($this->limit);
        }

        if (0 < $this->offset) {
            $builder->offset($this->offset);
        }

        return $builder;
    }

    /**
     * @param SimpleFilter[] $filters
     */
    private function mergeSimpleFilters(array $filters): SimpleFilter
    {
        if ([] === $filters) {
            throw new InvalidArgumentException('$filters cannot be empty.');
        }

        $merged = [];
        $name = null;

        foreach ($filters as $filter) {
            $name = $filter->getName();

            if (\is_array($filter->getValue())) {
                $merged = array_merge($merged, $filter->getValue());
            } else {
                $merged[] = $filter->getValue();
            }
        }

        return new SimpleFilter($name, $merged);
    }

    /**
     * Columns of the order of the query, when iterate() can page it by keyset: the order ends with the id (unique) and
     * sorts on non-null columns only, on a platform of pagesByKeyset().
     *
     * @return null|non-empty-list<array{string, string, bool}> SQL expression, column, descending
     */
    private function keysetColumns(): ?array
    {
        if (self::ID !== array_key_last($this->orderBy) || !$this->pagesByKeyset()) {
            return null;
        }

        $columns = [];
        foreach ($this->orderBy as $field => $direction) {
            $expression = match (true) {
                self::ID === $field, self::CREATED_AT === $field => $field,
                // the column itself only: in a legacy table, upgraded or not, the rows do not hold what the order compares
                self::TRANSACTION_ID === $field && $this->nullTransactionIdAsEmpty && self::TRANSACTION_ID === $this->transactionColumn() => "COALESCE(transaction_id, '')",
                default => null,
            };
            if (null === $expression) {
                return null;
            }

            $columns[] = [$expression, $field, 'DESC' === mb_strtoupper($direction)];
        }

        return $columns;
    }

    /**
     * Keeps the rows that come after $row in the order of the query.
     *
     * @param non-empty-list<array{string, string, bool}> $keyset
     * @param array<string, mixed>                        $row
     */
    private function afterRow(Builder $builder, array $keyset, array $row): void
    {
        $conditions = [];
        foreach ($keyset as [$expression, $field, $descending]) {
            if (!\array_key_exists($field, $row)) {
                throw new InvalidArgumentException(\sprintf('The rows of "%s" have no "%s" column to page by.', $this->table, $field));
            }

            $value = $row[$field];
            $value = self::ID === $field ? (is_numeric($value) ? (int) $value : 0) : (\is_scalar($value) ? (string) $value : '');
            $conditions[] = [[\sprintf('%s %s ?', $expression, $descending ? '<' : '>'), [$value]], [\sprintf('%s = ?', $expression), [$value]]];
        }

        // a row comes after when it is past $row on a column and level with it on the columns before
        [$sql, $bindings] = array_pop($conditions)[0];
        while ([] !== $conditions) {
            [[$past, $pastBindings], [$level, $levelBindings]] = array_pop($conditions);
            $sql = \sprintf('%s OR (%s AND (%s))', $past, $level, $sql);
            $bindings = [...$pastBindings, ...$levelBindings, ...$bindings];
        }

        if (1 === \count($keyset)) {
            $builder->whereRaw($sql, $bindings);

            return;
        }

        [$expression, $field, $descending] = $keyset[0];
        $first = $row[$field];

        // the range on the first column alone first: PostgreSQL does not start an index scan from an OR
        $builder->whereRaw(\sprintf('%s %s ? AND (%s)', $expression, $descending ? '<=' : '>=', $sql), [self::ID === $field ? (is_numeric($first) ? (int) $first : 0) : (\is_scalar($first) ? (string) $first : ''), ...$bindings]);
    }

    /**
     * Platforms on which iterate() pages by keyset: they are tested, and MySQL and PostgreSQL send a whole result set
     * to PHP.
     */
    private function pagesByKeyset(): bool
    {
        return \in_array($this->connection->getDriverName(), ['mysql', 'mariadb', 'pgsql', 'sqlite'], true);
    }

    /**
     * Groups queries by connection, in the order of their first query.
     *
     * @param list<Query> $queries
     *
     * @return list<non-empty-list<Query>>
     */
    private static function byConnection(array $queries): array
    {
        $groups = [];
        foreach ($queries as $query) {
            $groups[spl_object_id($query->connection)][] = $query;
        }

        return array_values($groups);
    }

    /**
     * Reads a page of the transactions of queries sharing a connection.
     *
     * @param non-empty-list<Query> $group
     *
     * @return list<TransactionSummary>
     */
    private static function readTransactions(array $group, int $limit, int $offset): array
    {
        $first = $group[0];
        if (1 === \count($group) && !$first->isBeingUpgraded() && $offset + $limit <= self::WALK_MAX_TRANSACTIONS) {
            $walked = $first->walkTransactions($limit, $offset);
            if (null !== $walked) {
                return $walked;
            }
        }

        if (1 === \count($group) && !$first->isBeingUpgraded()) {
            $column = $first->transactionColumn();
            $rows = $first->buildTransactionQueryBuilder()
                ->selectRaw($first->transactionSelect().', MAX(created_at) AS last_at, COUNT(*) AS entries')
                ->groupByRaw($column.', '.$first->entryIdExpression())
                ->orderByRaw('MAX(created_at) DESC')
                ->orderByRaw(\sprintf("COALESCE(%s, '') DESC", $column))
                // the alias: MySQL does not match an expression on a grouped expression (only entries without
                // transaction id have one, so where nulls sort does not matter)
                ->orderByRaw('entry_id DESC')
                ->limit($limit)
                ->offset($offset)
                ->get()
            ;
        } else {
            $union = self::union($group, static fn (Query $query): Builder => $query->buildTransactionQueryBuilder()
                ->selectRaw($query->transactionSelect().', MAX(created_at) AS last_at, COUNT(*) AS entries')
                // entry_table grouped too: MySQL does not see that it depends on a grouped COALESCE() (upgraded table)
                ->groupByRaw(implode(', ', [$query->transactionColumn(), $query->entryIdExpression(), $query->entryTableExpression()])), true);
            $rows = $first->connection->query()
                ->fromSub($union, 'u')
                ->selectRaw('tx, entry_id, entry_table, MAX(last_at) AS last_at, SUM(entries) AS entries')
                ->groupBy(['tx', 'entry_id', 'entry_table'])
                ->orderByRaw("MAX(last_at) DESC, COALESCE(tx, '') DESC, COALESCE(entry_table, '') DESC, COALESCE(entry_id, 0) DESC")
                ->limit($limit)
                ->offset($offset)
                ->get()
            ;
        }

        $summaries = [];
        foreach ($rows as $row) {
            $row = (array) $row;
            $lastAt = $row['last_at'] ?? null;
            \assert(\is_string($lastAt));
            $summaries[] = new TransactionSummary(
                \is_scalar($row['tx'] ?? null) ? (string) $row['tx'] : null,
                is_numeric($row['entry_id'] ?? null) ? (int) $row['entry_id'] : null,
                \is_string($row['entry_table'] ?? null) ? $row['entry_table'] : null,
                new \DateTimeImmutable($lastAt, $first->timezone),
                is_numeric($row['entries'] ?? null) ? (int) $row['entries'] : 0,
            );
        }

        return $summaries;
    }

    /**
     * Reads a page of the transactions of the query by walking its entries most recent first, on the created_at index,
     * until $offset + $limit transactions are found: the first pages do not group the whole table. Null when the walk
     * reads, or would read at the rate of its first batches, more than WALK_MAX_ROWS entries (very large transactions):
     * the caller groups the table instead.
     *
     * The walk reads every entry of the instant where it stops, so that the transactions of that instant keep the order
     * of a grouped read (date of their most recent entry, then transaction id, both descending).
     *
     * @return null|list<TransactionSummary>
     */
    private function walkTransactions(int $limit, int $offset): ?array
    {
        $column = $this->transactionColumn();

        /** @var array<string, array{?string, ?int, string}> $found transaction id or entry id => [transaction id, entry id, date] */
        $found = [];
        $boundary = null;
        $last = null;
        $read = 0;
        $batch = self::WALK_FIRST_BATCH;
        while (true) {
            $builder = $this->buildTransactionQueryBuilder()
                ->selectRaw(\sprintf('id, %s AS tx, created_at', $column))
                ->orderBy('created_at', 'desc')
                ->orderBy('id', 'desc')
                ->limit($batch)
            ;
            if (null !== $last) {
                // the range on created_at alone first: PostgreSQL does not start an index scan from an OR
                $builder->whereRaw('created_at <= ? AND (created_at < ? OR id < ?)', [$last[0], $last[0], $last[1]]);
            }

            $rows = $builder->get()->all();
            foreach ($rows as $row) {
                $row = (array) $row;
                $createdAt = $row['created_at'] ?? null;
                \assert(\is_string($createdAt));
                if (null !== $boundary && $createdAt !== $boundary) {
                    break 2;
                }

                $transactionId = \is_scalar($row['tx'] ?? null) ? (string) $row['tx'] : null;
                $entryId = is_numeric($row['id'] ?? null) ? (int) $row['id'] : 0;
                $found[null === $transactionId ? '#'.$entryId : '='.$transactionId] ??= [$transactionId, null === $transactionId ? $entryId : null, $createdAt];
                if (null === $boundary && \count($found) >= $offset + $limit) {
                    $boundary = $createdAt;
                }

                $last = [$createdAt, $entryId];
            }

            $read += \count($rows);
            if (\count($rows) < $batch) {
                break;
            }

            // give up as soon as the entries read so far tell that the page needs more than WALK_MAX_ROWS of them
            if ($read >= self::WALK_MAX_ROWS || (null === $boundary && $read * ($offset + $limit) > self::WALK_MAX_ROWS * \count($found))) {
                return null;
            }

            $batch = min($batch * 2, self::WALK_MAX_BATCH);
        }

        return $this->summaries($found, $limit, $offset);
    }

    /**
     * Walks the entries that come after the transaction $after (raw date of its most recent entry, transaction id or
     * '', entry id or 0), most recent first, until $limit transactions are found. An entry of a transaction met first
     * below the top of the walk belongs to a transaction listed before the cursor when the transaction has a more
     * recent entry: each batch checks the most recent entry of the transactions it meets, on the transaction index.
     * Null when the walk reads, or would read at the rate of the entries it keeps, more than WALK_MAX_ROWS entries.
     *
     * @param array{string, string, int} $after
     *
     * @return null|list<TransactionSummary>
     */
    private function walkTransactionsAfter(array $after, int $limit): ?array
    {
        $column = $this->transactionColumn();

        /** @var array<string, array{?string, ?int, string}> $found transaction id or entry id => [transaction id, entry id, date] */
        $found = [];

        /** @var array<string, true> $skipped transactions listed before the cursor */
        $skipped = [];
        $last = [$after[0], PHP_INT_MAX];
        $read = 0;
        // entries of the transactions not listed before the cursor
        $useful = 0;
        $batch = self::WALK_FIRST_BATCH;
        while (true) {
            $rows = $this->buildTransactionQueryBuilder()
                ->selectRaw(\sprintf('id, %s AS tx, created_at', $column))
                // the range on created_at alone first: PostgreSQL does not start an index scan from an OR
                ->whereRaw('created_at <= ? AND (created_at < ? OR id < ?)', [$last[0], $last[0], $last[1]])
                ->orderBy('created_at', 'desc')
                ->orderBy('id', 'desc')
                ->limit($batch)
                ->get()
                ->all()
            ;

            /** @var array<string, string> $met transactions met first in this batch => date of that entry */
            $met = [];
            foreach ($rows as $row) {
                $row = (array) $row;
                $createdAt = $row['created_at'] ?? null;
                \assert(\is_string($createdAt));
                $transactionId = \is_scalar($row['tx'] ?? null) ? (string) $row['tx'] : null;
                $entryId = is_numeric($row['id'] ?? null) ? (int) $row['id'] : 0;
                $last = [$createdAt, $entryId];
                $key = null === $transactionId ? '#'.$entryId : '='.$transactionId;
                if (isset($skipped[$key])) {
                    continue;
                }

                ++$useful;
                if (isset($found[$key])) {
                    continue;
                }

                // the transactions of the cursor's instant listed up to the cursor
                if ($createdAt === $after[0] && [$transactionId ?? '', null === $transactionId ? $entryId : 0] >= [$after[1], $after[2]]) {
                    $skipped[$key] = true;

                    continue;
                }

                $found[$key] = [$transactionId, null === $transactionId ? $entryId : null, $createdAt];
                if (null !== $transactionId) {
                    $met[$transactionId] = $createdAt;
                }
            }

            // a transaction met below its most recent entry has been listed before the cursor
            if ([] !== $met) {
                $latest = [];
                // by chunks: old SQLite versions bind at most 999 parameters
                foreach (array_chunk(\array_map(\strval(...), array_keys($met)), 500) as $chunk) {
                    $latestRows = $this->buildTransactionQueryBuilder()
                        ->selectRaw(\sprintf('%s AS tx, MAX(created_at) AS last_at', $column))
                        ->whereRaw(\sprintf('%s IN (%s)', $column, implode(', ', array_fill(0, \count($chunk), '?'))), $chunk)
                        ->groupByRaw($column)
                        ->get()
                    ;
                    foreach ($latestRows as $latestRow) {
                        $latestRow = (array) $latestRow;
                        if (\is_scalar($latestRow['tx'] ?? null)) {
                            $latest[(string) $latestRow['tx']] = $latestRow['last_at'] ?? null;
                        }
                    }
                }

                foreach ($met as $transactionId => $createdAt) {
                    if (($latest[(string) $transactionId] ?? null) !== $createdAt) {
                        unset($found['='.$transactionId]);
                        $skipped['='.$transactionId] = true;
                    }
                }
            }

            $read += \count($rows);
            if (\count($rows) < $batch) {
                break;
            }

            // done once the instant of the last transaction of the page is read whole
            $boundary = \count($found) >= $limit ? array_values($found)[$limit - 1][2] : null;
            if (null !== $boundary && $last[0] !== $boundary) {
                break;
            }

            if ($read >= self::WALK_MAX_ROWS || (null === $boundary && $useful * $limit > self::WALK_MAX_ROWS * \count($found))) {
                return null;
            }

            $batch = min($batch * 2, self::WALK_MAX_BATCH);
        }

        return $this->summaries($found, $limit, 0);
    }

    /**
     * Date of a transaction as the audit table stores it, so that the walk compares it with the stored dates as they
     * are: SQLite compares them as strings, PostgreSQL trims the trailing zeros of their fractions.
     */
    private function rawDateOf(TransactionSummary $transaction): string
    {
        $date = $transaction->createdAt->setTimezone($this->timezone)->format('Y-m-d H:i:s.u');

        // the most recent stored date up to that instant: the instant itself when an entry has it
        $stored = $this->connection->table($this->table)
            ->where('created_at', '<=', $date)
            ->orderBy('created_at', 'desc')
            ->limit(1)
            ->value('created_at')
        ;

        return \is_string($stored) && new \DateTimeImmutable($stored, $this->timezone)->format('Y-m-d H:i:s.u') === $date ? $stored : $date;
    }

    /**
     * Sorts the transactions a walk found, keeps a page of them and counts their entries.
     *
     * @param array<string, array{?string, ?int, string}> $found
     *
     * @return list<TransactionSummary>
     */
    private function summaries(array $found, int $limit, int $offset): array
    {
        $column = $this->transactionColumn();
        $page = \array_map(fn (array $transaction): array => [$transaction[0], $transaction[1], new \DateTimeImmutable($transaction[2], $this->timezone)], array_values($found));
        usort($page, static fn (array $a, array $b): int => [$b[2], $b[0] ?? '', $b[1] ?? 0] <=> [$a[2], $a[0] ?? '', $a[1] ?? 0]);
        $page = \array_slice($page, $offset, $limit);

        // number of entries of each transaction, with the filters of the query, on the transaction index
        $transactionIds = array_values(array_filter(array_column($page, 0), \is_string(...)));
        $entries = [];
        if ([] !== $transactionIds) {
            $rows = $this->buildTransactionQueryBuilder()
                ->selectRaw(\sprintf('%s AS tx, COUNT(*) AS entries', $column))
                ->whereRaw(\sprintf('%s IN (%s)', $column, implode(', ', array_fill(0, \count($transactionIds), '?'))), $transactionIds)
                ->groupByRaw($column)
                ->get()
            ;
            foreach ($rows as $row) {
                $row = (array) $row;
                if (\is_scalar($row['tx'] ?? null) && is_numeric($row['entries'] ?? null)) {
                    $entries[(string) $row['tx']] = (int) $row['entries'];
                }
            }
        }

        return \array_map(fn (array $transaction): TransactionSummary => new TransactionSummary(
            $transaction[0],
            $transaction[1],
            null === $transaction[0] ? $this->table : null,
            $transaction[2],
            null === $transaction[0] ? 1 : $entries[$transaction[0]] ?? 0,
        ), $page);
    }

    /**
     * Joins the statements built for queries sharing a connection (their bindings follow).
     *
     * @param non-empty-list<Query>    $group
     * @param callable(Query): Builder $build
     */
    private static function union(array $group, callable $build, bool $all): Builder
    {
        $union = $build($group[0]);
        foreach (\array_slice($group, 1) as $query) {
            $union->union($build($query), $all);
        }

        return $union;
    }

    /**
     * @return array{\DateTimeImmutable, string, string, int}
     */
    private static function transactionSortKey(TransactionSummary $summary): array
    {
        return [$summary->createdAt, $summary->transactionId ?? '', $summary->table ?? '', $summary->entryId ?? 0];
    }

    /**
     * @return list<string>
     */
    private function columns(): array
    {
        return $this->columns ??= array_values(\array_map(\strval(...), $this->connection->getSchemaBuilder()->getColumnListing($this->table)));
    }

    /**
     * An upgraded legacy table keeps its transaction_hash column next to transaction_id (see
     * SchemaManager::updateAuditTable()): its entries written before schema v2 have no transaction_id.
     */
    private function isBeingUpgraded(): bool
    {
        return \in_array(self::TRANSACTION_ID, $this->columns(), true) && \in_array(self::LEGACY_TRANSACTION_HASH, $this->columns(), true);
    }

    /**
     * Expression of the transaction id of an entry: in an upgraded legacy table, the hash of an entry written before
     * schema v2.
     */
    private function transactionColumn(): string
    {
        return $this->isBeingUpgraded()
            ? \sprintf('COALESCE(%s, %s)', self::TRANSACTION_ID, self::LEGACY_TRANSACTION_HASH)
            : $this->getTransactionColumn();
    }

    /**
     * Id of an entry without transaction id, which is a transaction of its own; null for the others.
     */
    private function entryIdExpression(): string
    {
        return \sprintf('CASE WHEN %s IS NULL THEN id END', $this->transactionColumn());
    }

    /**
     * Table of an entry without transaction id; null for the others.
     */
    private function entryTableExpression(): string
    {
        return \sprintf('CASE WHEN %s IS NULL THEN %s END', $this->transactionColumn(), $this->connection->getPdo()->quote($this->table));
    }

    /**
     * Columns identifying a transaction: its id, or the id and table of an entry without transaction id.
     */
    private function transactionSelect(): string
    {
        return \sprintf('%s AS tx, %s AS entry_id, %s AS entry_table', $this->transactionColumn(), $this->entryIdExpression(), $this->entryTableExpression());
    }

    /**
     * Statement on the audit table with the filters of the query, without its order and limit.
     */
    private function buildTransactionQueryBuilder(): Builder
    {
        return $this->buildWhere($this->connection->table($this->table));
    }

    private function checkFilter(string $filter): void
    {
        if (!\in_array($filter, $this->getSupportedFilters(), true)) {
            throw new InvalidArgumentException(\sprintf(
                'Unsupported "%s" filter, allowed filters: %s.',
                $filter,
                implode(', ', $this->getSupportedFilters())
            ));
        }
    }
}
