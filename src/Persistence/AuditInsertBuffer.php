<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Eloquent\Persistence;

/**
 * Audit entries of the database transaction being committed, written with multi-row INSERT statements (`batch_size`
 * option).
 *
 * The audit entries are written by flush(), right before the COMMIT, or as soon as `batch_size` entries are
 * buffered. That early flush runs while an audit entry is persisted, where the auditor ignores the exception when
 * another storage provider persisted the entry: its failure is kept and rethrown by the next flush(), so that the
 * commit fails instead of losing audit entries.
 *
 * A statement of a single row (a change made outside a transaction, mostly) is the single-row statement of the
 * provider, prepared once per connection and table: on PostgreSQL, whose driver prepares statements on the server,
 * preparing and deallocating a statement for each change costs more than the multi-row INSERT saves.
 *
 * @internal
 */
final class AuditInsertBuffer implements \Countable
{
    /**
     * Rows per statement on SQLite: 999 bound parameters at most before SQLite 3.32.
     */
    private const int SQLITE_MAX_ROWS = 99;

    /**
     * Rows per statement on MySQL, MariaDB and PostgreSQL: 5000 bound parameters, far below their limit of 65535.
     */
    private const int MAX_ROWS = 500;

    /**
     * Rows per statement on a driver without a known limit of bound parameters.
     */
    private const int DEFAULT_MAX_ROWS = 99;

    /**
     * Bytes of string values per statement, a row larger than that being written alone: MySQL and MariaDB reject a
     * statement larger than max_allowed_packet (as low as 1 MiB on older or tuned servers).
     */
    private const int MAX_BYTES = 1_024 * 1_024;

    /**
     * Buffered rows grouped by connection and table, in the order of their first row.
     *
     * @var array<string, array{\PDO, string, list<list<mixed>>, list<string>}>
     */
    private array $groups = [];

    private int $count = 0;

    private ?\Throwable $failure = null;

    /**
     * @param positive-int                                             $batchSize  rows buffered before they are written
     * @param null|\Closure(\PDO, string, list<string>): \PDOStatement $prepareRow single-row INSERT statement of a table,
     *                                                                             kept prepared by the caller across
     *                                                                             transactions (a statement prepared for
     *                                                                             each write without it)
     */
    public function __construct(
        public readonly int $batchSize,
        private readonly ?\Closure $prepareRow = null,
    ) {}

    /**
     * Buffers a row of $table, whose values are ordered like $columns, and writes every buffered row once $batchSize
     * rows are buffered.
     *
     * @param list<mixed>  $row
     * @param list<string> $columns
     */
    public function add(\PDO $pdo, string $table, array $row, array $columns): void
    {
        if ($this->failure instanceof \Throwable) {
            // the commit is going to fail: these rows will never be written
            return;
        }

        $key = spl_object_id($pdo).'.'.$table;
        $this->groups[$key] ??= [$pdo, $table, [], $columns];
        $this->groups[$key][2][] = $row;
        ++$this->count;

        if ($this->count >= $this->batchSize) {
            try {
                $this->write();
            } catch (\Throwable $throwable) {
                $this->fail($throwable);
            }
        }
    }

    /**
     * Memorises a failure to report by the next flush() (only the first one: it is the probable cause of the next
     * ones) and drops the buffered rows: the commit is going to fail, they will never be written.
     */
    public function fail(\Throwable $throwable): void
    {
        $this->failure ??= $throwable;
        $this->groups = [];
        $this->count = 0;
    }

    /**
     * Writes every buffered row. Rethrows the failure of an early flush, if any. The buffer is empty afterwards,
     * whether the rows could be written or not.
     */
    public function flush(): void
    {
        if ($this->failure instanceof \Throwable) {
            $failure = $this->failure;
            $this->discard();

            throw $failure;
        }

        $this->write();
    }

    /**
     * Drops every buffered row and the failure of an early flush, if any, without writing anything.
     */
    public function discard(): void
    {
        $this->groups = [];
        $this->count = 0;
        $this->failure = null;
    }

    /**
     * Number of buffered rows. A failure memorised by an early flush is not counted: an empty buffer may still have
     * a failure to report, flush() must always be called when the transaction is committed.
     */
    public function count(): int
    {
        return $this->count;
    }

    private function write(): void
    {
        $groups = $this->groups;
        $this->groups = [];
        $this->count = 0;

        foreach ($groups as [$pdo, $table, $rows, $columns]) {
            // PostgreSQL gives the placeholders of an INSERT the types of their columns (JSON included): no cast needed
            $placeholders = '('.implode(', ', array_fill(0, \count($columns), '?')).')';
            foreach ($this->chunks($rows, $this->maxRowsPerStatement($pdo->getAttribute(\PDO::ATTR_DRIVER_NAME))) as $chunk) {
                if (1 === \count($chunk) && $this->prepareRow instanceof \Closure) {
                    ($this->prepareRow)($pdo, $table, $columns)->execute($chunk[0]);

                    continue;
                }

                $statement = $pdo->prepare(\sprintf(
                    'INSERT INTO %s (%s) VALUES %s',
                    $table,
                    implode(', ', $columns),
                    implode(', ', array_fill(0, \count($chunk), $placeholders))
                ));
                $statement->execute(array_merge(...$chunk));
            }
        }
    }

    /**
     * Splits the rows into chunks of at most $maxRows rows and MAX_BYTES bytes of string values.
     *
     * @param list<list<mixed>> $rows
     * @param positive-int      $maxRows
     *
     * @return iterable<non-empty-list<list<mixed>>>
     */
    private function chunks(array $rows, int $maxRows): iterable
    {
        $chunk = [];
        $bytes = 0;
        foreach ($rows as $row) {
            $rowBytes = 0;
            foreach ($row as $value) {
                if (\is_string($value)) {
                    $rowBytes += mb_strlen($value, '8bit'); // bytes, not characters
                }
            }

            if ([] !== $chunk && (\count($chunk) >= $maxRows || $bytes + $rowBytes > self::MAX_BYTES)) {
                yield $chunk;

                $chunk = [];
                $bytes = 0;
            }

            $chunk[] = $row;
            $bytes += $rowBytes;
        }

        if ([] !== $chunk) {
            yield $chunk;
        }
    }

    /**
     * @return positive-int
     */
    private function maxRowsPerStatement(mixed $driver): int
    {
        return match ($driver) {
            'sqlite' => self::SQLITE_MAX_ROWS,
            'mysql', 'pgsql' => self::MAX_ROWS,
            default => self::DEFAULT_MAX_ROWS,
        };
    }
}
