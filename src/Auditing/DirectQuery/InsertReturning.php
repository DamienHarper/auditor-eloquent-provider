<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Eloquent\Auditing\DirectQuery;

/**
 * An INSERT statement with a RETURNING clause that gives the auditor every column of the rows it inserts (PostgreSQL,
 * SQLite 3.35+, MariaDB 10.5+), followed by what the RETURNING clause of the application asks for, if it has one:
 *
 *     INSERT INTO posts (title) VALUES (?) RETURNING *, NULL AS dh_auditor_returning, "id"
 *
 * @internal
 */
final readonly class InsertReturning
{
    /** Column between those of the table and those of the application. */
    private const string MARKER = 'dh_auditor_returning';

    /**
     * @param string        $sql             the statement to run
     * @param bool          $isReturning     whether the application has a RETURNING clause
     * @param bool          $returnsEveryRow whether that clause starts with `*`
     * @param list<?string> $names           names of its other items, null when they are not known
     */
    private function __construct(
        public string $sql,
        private bool $isReturning = false,
        private bool $returnsEveryRow = false,
        private array $names = [],
    ) {}

    /**
     * Null when the RETURNING clause of the statement cannot be told apart from the one of the auditor.
     */
    public static function of(SqlStatement $statement): ?self
    {
        if (null === $statement->returningSql) {
            return new self($statement->insertSql.' RETURNING *');
        }

        $returned = SqlStatement::returnedNames($statement->returningSql);
        if (null === $returned) {
            return null;
        }

        [$returnsEveryRow, $names] = $returned;
        if ($returnsEveryRow && [] === $names) {
            return new self($statement->insertSql.' RETURNING *', true, true);
        }

        // MySQL and MariaDB only read a * that comes first
        $items = $returnsEveryRow ? preg_replace('~^\*\s*,~', '', $statement->returningSql, 1, $count) : $statement->returningSql;
        if ($returnsEveryRow && 1 !== $count) {
            return null;
        }

        return new self(\sprintf('%s RETURNING *, NULL AS %s, %s', $statement->insertSql, self::MARKER, $items), true, $returnsEveryRow, $names);
    }

    /**
     * Reads the rows of the statement, once run.
     *
     * @param int  $limit         rows to keep for the auditor, at most (the application gets all of its own)
     * @param bool $hasKnownNames whether the names read in the statement are those the database gives (PostgreSQL)
     *
     * @return array{list<array<string, mixed>>, ReturnedRows, array<string, mixed>} the rows, what the application gets,
     *                                                                               and the last row, kept or not
     */
    public function read(\PDOStatement $statement, int $limit, bool $hasKnownNames): array
    {
        $names = [];
        $offset = $statement->columnCount() - \count($this->names);
        $count = 0;
        $rows = [];
        $last = [];
        $returned = [];
        $columns = null;
        while (\is_array($record = $statement->fetch(\PDO::FETCH_NAMED))) {
            if (null === $columns) {
                $columns = $this->columnsOf($record);
                foreach ($this->names as $i => $name) {
                    // on PostgreSQL, PDO runs queries to describe a column: only done for the names that the statement does
                    // not tell (TRUE is not a name)
                    $meta = $hasKnownNames && null !== $name && \array_key_exists($name, $record) ? null : $statement->getColumnMeta($offset + $i);
                    $names[] = \is_array($meta) ? $meta['name'] : (string) $name;
                }
            }

            $row = [];
            foreach ($columns as $column) {
                $row[$column] = $this->first($record[$column]);
            }

            if ($this->isReturning) {
                $returned[] = [...$this->returnsEveryRow ? array_values($row) : [], ...$this->itemsOf($record, $names, $columns)];
            }

            $last = $row;
            if (++$count <= $limit) {
                $rows[] = array_map($this->contents(...), $row);
            }
        }

        // released before the transaction is committed (SQLite)
        $statement->closeCursor();

        $columnCount = match (true) {
            !$this->isReturning => 0,
            !$this->returnsEveryRow => \count($this->names),
            default => $offset - ([] === $this->names ? 0 : 1) + \count($this->names),
        };

        return [$rows, new ReturnedRows($count, $columnCount, null === $columns ? [] : [...$this->returnsEveryRow ? $columns : [], ...$names], $returned), $last];
    }

    /**
     * The columns of the table: those before the marker.
     *
     * @param array<array-key, mixed> $record
     *
     * @return list<string>
     */
    private function columnsOf(array $record): array
    {
        $columns = array_map(strval(...), array_keys($record));
        $marker = array_search(self::MARKER, $columns, true);

        return false === $marker ? $columns : \array_slice($columns, 0, $marker);
    }

    /**
     * What the application asked for. PDO::FETCH_NAMED gives the values of the columns that have the same name as a list,
     * in the order of the statement: the column of the table first.
     *
     * @param array<array-key, mixed> $record
     * @param list<string>            $names
     * @param list<string>            $columns
     *
     * @return list<mixed>
     */
    private function itemsOf(array $record, array $names, array $columns): array
    {
        $read = array_fill_keys($columns, 1);
        $items = [];
        foreach ($names as $name) {
            $index = $read[$name] ?? 0;
            $read[$name] = $index + 1;
            $value = $record[$name];
            $items[] = \is_array($value) ? $value[$index] : $value;
        }

        return $items;
    }

    private function first(mixed $value): mixed
    {
        return \is_array($value) ? $value[0] : $value;
    }

    /**
     * pdo_pgsql gives the binary columns as streams, which the application may read too.
     */
    private function contents(mixed $value): mixed
    {
        if (!\is_resource($value)) {
            return $value;
        }

        $contents = stream_get_contents($value);
        rewind($value);

        return $contents;
    }
}
