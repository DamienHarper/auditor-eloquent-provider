<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Eloquent\Auditing\Integrity;

use DH\Auditor\Exception\InvalidArgumentException;
use DH\Auditor\Integrity\EntryHasher;
use DH\Auditor\Provider\Eloquent\Tests\Auditing\Integrity\ChainHeadsTest;
use Illuminate\Database\Connection;
use Illuminate\Database\MySqlConnection;
use Illuminate\Database\PostgresConnection;
use Illuminate\Database\SQLiteConnection;

/**
 * Heads of the chained audit tables written by one database transaction.
 *
 * The head of an audit table (a row of the chain table) holds the hash of its last entry. A transaction locks the
 * heads of the tables it writes to (SELECT … FOR UPDATE) before its first chained entry, so that the entries of
 * concurrent transactions are chained one transaction after the other: the lock is held until the COMMIT, and the ids
 * of the entries follow the chain. The heads known up front are locked at once, in the order of their names, so that
 * two transactions never wait for each other; a table found later is locked when its first entry is linked.
 *
 * save() writes the heads that moved: it must run in the same database transaction, before the COMMIT.
 *
 * A head is only locked once it exists: a locking read of a missing row would lock the gap where concurrent
 * transactions create it, and they would deadlock (InnoDB). A head not known to exist yet (KnownHeads, per provider)
 * is first created if missing, by a statement that leaves an existing one as it is.
 *
 * SQLite has no row lock: a transaction that has written to the database holds its write lock until the COMMIT,
 * which serializes the writers the same way.
 *
 * @internal
 *
 * @see ChainHeadsTest
 */
final class ChainHeads
{
    /**
     * Heads read or moved, by PDO and lowercased table: PDO, table, hash, whether it moved.
     *
     * @var array<string, array{\PDO, string, string, bool}>
     */
    private array $heads = [];

    private readonly KnownHeads $known;

    public function __construct(private readonly string $chainTable, ?KnownHeads $known = null)
    {
        $this->known = $known ?? new KnownHeads();
    }

    /**
     * Locks the heads of the given audit tables that are not locked yet, creating the missing ones at the start of
     * the chain.
     *
     * @param iterable<string> $auditTables
     */
    public function lock(Connection $connection, iterable $auditTables): void
    {
        $pdo = $connection->getPdo();
        $missing = [];
        foreach ($auditTables as $auditTable) {
            if (!isset($this->heads[$this->key($pdo, $auditTable)])) {
                $missing[mb_strtolower($auditTable)] = $auditTable;
            }
        }

        if ([] === $missing) {
            return;
        }

        $this->assertTransaction($pdo);
        ksort($missing, SORT_STRING);

        $unknown = array_filter($missing, fn (string $auditTable): bool => !$this->known->has($pdo, $auditTable));
        if ([] !== $unknown) {
            // A table chained for the first time (or created by a migration, which writes no rows) gets its head at
            // the start of the chain; an existing head is left as it is. A concurrent transaction creating the same
            // head waits for this one, then creates nothing.
            $this->createHeads($connection, $pdo, $unknown);
            $this->known->add($pdo, $unknown);
        }

        $missing = $this->read($connection, $pdo, $missing);
        if ([] === $missing) {
            return;
        }

        // deleted since they were found: created again
        $this->known->forget($pdo, $missing);
        $this->createHeads($connection, $pdo, $missing);
        $missing = $this->read($connection, $pdo, $missing);
        if ([] !== $missing) {
            throw new \LogicException(\sprintf('The chain head of "%s" could not be created.', implode('", "', $missing)));
        }
    }

    /**
     * Links an entry to the chain of its table: returns its hash and the one of the entry before it, and moves the
     * head. The head is locked first if needed.
     *
     * @param array<string, mixed> $row the columns of the entry, as written
     *
     * @return array{string, string} hash, previous hash
     *
     * @throws InvalidArgumentException when a column of the entry cannot be read
     */
    public function link(Connection $connection, string $auditTable, array $row): array
    {
        $key = $this->key($connection->getPdo(), $auditTable);
        if (!isset($this->heads[$key])) {
            $this->lock($connection, [$auditTable]);
        }

        $previous = $this->heads[$key][2];
        $hash = EntryHasher::hash($row, $previous);
        $this->heads[$key][2] = $hash;
        $this->heads[$key][3] = true;

        return [$hash, $previous];
    }

    /**
     * Writes the heads that moved: one statement prepared per connection, executed for each table.
     */
    public function save(): void
    {
        $updatedAt = new \DateTimeImmutable('now', new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        $statements = [];
        foreach ($this->heads as $key => [$pdo, $auditTable, $hash, $moved]) {
            if (!$moved) {
                continue;
            }

            $statement = $statements[spl_object_id($pdo)] ??= $pdo->prepare(\sprintf('UPDATE %s SET hash = ?, updated_at = ? WHERE audit_table = ?', $this->chainTable));
            $statement->execute([$hash, $updatedAt, $auditTable]);
            $this->heads[$key][3] = false;
        }
    }

    /**
     * Whether a head moved since it was read or saved.
     */
    public function hasMoved(): bool
    {
        return array_any($this->heads, static fn (array $head): bool => $head[3]);
    }

    /**
     * Reads and locks the heads of $auditTables, and returns the tables without head.
     *
     * @param array<string, string> $auditTables by lowercased name, sorted
     *
     * @return array<string, string>
     */
    private function read(Connection $connection, \PDO $pdo, array $auditTables): array
    {
        $sql = \sprintf(
            'SELECT audit_table, hash FROM %s WHERE audit_table IN (%s) ORDER BY audit_table',
            $this->chainTable,
            implode(', ', array_fill(0, \count($auditTables), '?')),
        );
        if (!$connection instanceof SQLiteConnection) {
            $sql .= ' FOR UPDATE';
        }

        $statement = $pdo->prepare($sql);
        $statement->execute(array_values($auditTables));
        foreach ($statement->fetchAll(\PDO::FETCH_NUM) as [$auditTable, $hash]) {
            \assert(\is_string($auditTable) && \is_string($hash));
            $hash = mb_trim($hash);
            if (!EntryHasher::isHash($hash)) {
                throw new \LogicException(\sprintf('The chain head of "%s" holds no hash: it was modified.', $auditTable));
            }

            $lowercased = mb_strtolower($auditTable);
            if (isset($auditTables[$lowercased])) {
                $this->heads[$this->key($pdo, $auditTables[$lowercased])] = [$pdo, $auditTables[$lowercased], $hash, false];
                unset($auditTables[$lowercased]);
            }
        }

        return $auditTables;
    }

    /**
     * Creates the missing heads at the start of their chain. On MySQL and MariaDB, the row found is locked for update
     * at once: the shared lock INSERT IGNORE takes on a row created meanwhile would deadlock with the FOR UPDATE that
     * follows.
     *
     * @param array<string, string> $auditTables
     */
    private function createHeads(Connection $connection, \PDO $pdo, array $auditTables): void
    {
        $conflict = match (true) {
            $connection instanceof MySqlConnection => ' ON DUPLICATE KEY UPDATE hash = hash',
            $connection instanceof PostgresConnection, $connection instanceof SQLiteConnection => ' ON CONFLICT (audit_table) DO NOTHING',
            default => '',
        };

        $updatedAt = new \DateTimeImmutable('now', new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        $statement = $pdo->prepare(\sprintf('INSERT INTO %s (audit_table, hash, updated_at) VALUES (?, ?, ?)%s', $this->chainTable, $conflict));
        foreach ($auditTables as $auditTable) {
            $statement->execute([$auditTable, EntryHasher::GENESIS, $updatedAt]);
        }
    }

    private function assertTransaction(\PDO $pdo): void
    {
        if (!$pdo->inTransaction()) {
            throw new \LogicException('The entries of a chained audit table must be written in a database transaction of its storage connection: store the audit table on the connection of the model it audits.');
        }
    }

    private function key(\PDO $pdo, string $auditTable): string
    {
        return spl_object_id($pdo).'.'.mb_strtolower($auditTable);
    }
}
