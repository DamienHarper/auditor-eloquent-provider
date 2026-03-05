<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Eloquent\Persistence\Reader;

use DH\Auditor\Exception\InvalidArgumentException;
use DH\Auditor\Model\Entry;
use DH\Auditor\Provider\Eloquent\Persistence\Reader\Filter\FilterInterface;
use DH\Auditor\Provider\Eloquent\Persistence\Reader\Filter\SimpleFilter;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;

final class Query
{
    public const string TYPE = 'type';

    public const string CREATED_AT = 'created_at';

    public const string TRANSACTION_HASH = 'transaction_hash';

    public const string OBJECT_ID = 'object_id';

    public const string USER_ID = 'blame_id';

    public const string ID = 'id';

    public const string DISCRIMINATOR = 'discriminator';

    public const string JSON = 'json';

    public const int PAGE_SIZE = 50;

    /** @var array<string, FilterInterface[]> */
    private array $filters = [];

    /** @var array<string, string> */
    private array $orderBy = [];

    private int $offset = 0;

    private int $limit = 0;

    private readonly \DateTimeZone $timezone;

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
            if (isset($row['created_at']) && \is_string($row['created_at'])) {
                $row['created_at'] = new \DateTimeImmutable($row['created_at'], $this->timezone);
            }

            $result[] = Entry::fromArray($row);
        }

        return $result;
    }

    public function count(): int
    {
        $builder = $this->buildQueryBuilder();

        try {
            return (int) $builder->count('id');
        } catch (\Exception) {
            return 0;
        }
    }

    public function addFilter(FilterInterface $filter): self
    {
        $this->checkFilter($filter->getName());
        $this->filters[$filter->getName()][] = $filter;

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

    public function resetOrderBy(): self
    {
        $this->orderBy = [];

        return $this;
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
        return [self::ID, self::TYPE, self::OBJECT_ID, self::DISCRIMINATOR, self::TRANSACTION_HASH, self::USER_ID, self::CREATED_AT, self::JSON];
    }

    /**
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

        $builder = $this->buildWhere($builder);
        $builder = $this->buildOrderBy($builder);

        return $this->buildLimit($builder);
    }

    private function buildWhere(Builder $builder): Builder
    {
        foreach ($this->filters as $rawFilters) {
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
                    $merged = $this->mergeSimpleFilters($filters);
                    $data = $merged->getSQL();
                    $this->applyFilter($builder, $data);
                } else {
                    foreach ($filters as $filter) {
                        $data = $filter->getSQL();
                        $this->applyFilter($builder, $data);
                    }
                }
            }
        }

        return $builder;
    }

    /**
     * @param array{sql: string, params: array<string, mixed>} $data
     */
    private function applyFilter(Builder $builder, array $data): void
    {
        $sql = $data['sql'];
        $params = $data['params'];

        if ([] === $params) {
            $builder->whereRaw($sql);
        } else {
            // Convert named placeholders (:name) to positional (?) for Illuminate
            $positional = [];
            $sql = preg_replace_callback('/:(\w+)/', static function (array $matches) use ($params, &$positional): string {
                $key = $matches[1];
                if (\array_key_exists($key, $params)) {
                    if (\is_array($params[$key])) {
                        $positional = array_merge($positional, $params[$key]);

                        return implode(', ', array_fill(0, \count($params[$key]), '?'));
                    }

                    $positional[] = $params[$key];
                }

                return '?';
            }, $sql);

            $builder->whereRaw($sql, $positional);
        }
    }

    private function buildOrderBy(Builder $builder): Builder
    {
        foreach ($this->orderBy as $field => $direction) {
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
