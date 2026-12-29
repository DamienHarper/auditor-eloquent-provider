<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Eloquent\Auditing\DirectQuery;

/**
 * What the application gets from an INSERT statement the auditor ran with a RETURNING clause of its own: the rows of
 * the RETURNING clause of the application, if it has one, and the number of rows inserted.
 *
 * @internal
 */
final class ReturnedRows
{
    private int $position = 0;

    /**
     * @param int               $count       rows inserted
     * @param int               $columnCount columns the application asked for, 0 without RETURNING clause
     * @param list<string>      $names       their names, empty when no row was inserted
     * @param list<list<mixed>> $rows
     */
    public function __construct(
        public readonly int $count,
        public readonly int $columnCount = 0,
        private readonly array $names = [],
        private readonly array $rows = [],
    ) {}

    /**
     * The next row as PDOStatement::fetch() gives it, false after the last one.
     */
    public function next(int $mode, int $column = 0): mixed
    {
        $row = $this->rows[$this->position] ?? null;
        if (null === $row) {
            return false;
        }

        ++$this->position;

        return match ($mode) {
            \PDO::FETCH_OBJ, \PDO::FETCH_LAZY => (object) $this->named($row),
            \PDO::FETCH_ASSOC => $this->named($row),
            \PDO::FETCH_NUM => $row,
            \PDO::FETCH_BOTH => $this->both($row),
            \PDO::FETCH_COLUMN => \array_key_exists($column, $row) ? $row[$column] : throw new \ValueError('Invalid column index'),
            default => throw new \PDOException(\sprintf('The rows returned by an audited INSERT statement cannot be fetched with mode %d: use PDO::FETCH_OBJ, FETCH_ASSOC, FETCH_NUM, FETCH_BOTH, FETCH_COLUMN or FETCH_KEY_PAIR.', $mode)),
        };
    }

    /**
     * The rows left, as PDOStatement::fetchAll() gives them.
     *
     * @return array<mixed>
     */
    public function all(int $mode, int $column = 0): array
    {
        if (\PDO::FETCH_KEY_PAIR === $mode) {
            $rows = \array_slice($this->rows, $this->position);
            $this->close();

            return array_column($rows, 1, 0);
        }

        $all = [];
        while (isset($this->rows[$this->position])) {
            $all[] = $this->next($mode, $column);
        }

        return $all;
    }

    public function close(): void
    {
        $this->position = \count($this->rows);
    }

    /**
     * @param list<mixed> $row
     *
     * @return array<string, mixed>
     */
    private function named(array $row): array
    {
        $named = [];
        foreach ($this->names as $i => $name) {
            $named[$name] = $row[$i];
        }

        return $named;
    }

    /**
     * @param list<mixed> $row
     *
     * @return array<int|string, mixed>
     */
    private function both(array $row): array
    {
        $both = [];
        foreach ($this->names as $i => $name) {
            $both[$name] = $row[$i];
            $both[$i] = $row[$i];
        }

        return $both;
    }
}
