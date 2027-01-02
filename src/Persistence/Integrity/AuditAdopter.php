<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Eloquent\Persistence\Integrity;

use DH\Auditor\Exception\InvalidArgumentException;
use DH\Auditor\Integrity\EntryHasher;
use DH\Auditor\Provider\Eloquent\Configuration;
use DH\Auditor\Provider\Eloquent\EloquentProvider;
use DH\Auditor\Provider\Eloquent\Tests\Persistence\Integrity\IntegrityManagerTest;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Expression;

/**
 * Chains the entries an audit table holds from before it was chained (`audit:integrity:adopt` of auditor-laravel),
 * so that the whole table is one chain: the verification no longer reports them as written before the activation.
 *
 * It freezes those entries as they are when it runs: a change made to them before proves nothing. It is refused once
 * the table has a checkpoint, whose hashes would change. The legacy columns an upgraded table keeps
 * (`transaction_hash`, `blame_user`…) are hashed when they hold a value, as for the entries chained at the write.
 *
 * 1. With the head locked, the adoption is recorded in the chain table (the last old entry): until it is finished, no
 *    checkpoint can be written (seal, prune, redaction), and an interrupted run goes on where it stopped.
 * 2. The old entries are chained from the genesis in id order, by batches, one transaction each, without locking the
 *    chain head: the application keeps writing.
 * 3. With the head locked, in one transaction, the entries chained since the activation are linked again after the
 *    last old entry (each checked first: a broken chain is refused, not laundered), the head is moved and the
 *    adoption is cleared.
 *
 * Until it is finished, the verification reports the old entries not chained yet as unchained entries, with the
 * adoption_in_progress notice.
 *
 * @see IntegrityManagerTest
 */
final readonly class AuditAdopter
{
    public const int BATCH_SIZE = 1_000;

    public function __construct(private EloquentProvider $provider, private Configuration $configuration) {}

    /**
     * @return array{int, int} the number of old entries chained and of entries linked again (to chain and to link
     *                         again, with $dryRun)
     *
     * @throws \LogicException when the table cannot be adopted: it has checkpoints, or its chain is broken
     */
    public function adopt(Connection $connection, string $auditTable, int $batchSize = self::BATCH_SIZE, bool $dryRun = false): array
    {
        if ($batchSize < 1) {
            throw new \LogicException('The batch size must be at least 1.');
        }

        $this->assertNoCheckpoint($connection, $auditTable);

        // the last old entry of an interrupted run, or of this one
        $adoption = $this->adoption($connection, $auditTable);
        $lastOld = $adoption ?? self::int($connection->table($auditTable)->whereNull('hash')->max('id'));
        if (null === $lastOld) {
            // nothing written before the chain
            return [0, 0];
        }

        // null once every old entry is chained (a run interrupted before the link)
        $firstOld = self::int($connection->table($auditTable)->whereNull('hash')->where('id', '<=', $lastOld)->min('id'));
        // every old entry comes before the chain; on a resumed run, those before $firstOld were chained by the
        // interrupted one
        if (null !== $firstOld && $connection->table($auditTable)->whereNotNull('hash')->where('id', '>', null === $adoption ? 0 : $firstOld)->where('id', '<', $lastOld)->exists()) {
            throw new \LogicException(\sprintf('Entries of "%s" written after its chain started are not chained (up to #%d): run audit:verify.', $auditTable, $lastOld));
        }

        $old = $connection->table($auditTable)->whereNull('hash')->where('id', '<=', $lastOld)->count();

        // checked before anything is written: the entries after the old ones must be a chain from the genesis that ends
        // with the head (or there are none, and the head is at the genesis); the application keeps writing after it.
        // The head is read after the start: it names every entry committed before
        $start = $this->chainStart($connection, $auditTable, $lastOld);
        $head = $this->head($connection, $auditTable);
        // the first entry since the activation, committed between the two reads: the head names it
        $start ??= EntryHasher::GENESIS === $head ? null : $this->chainStart($connection, $auditTable, $lastOld);
        if (null === $start && EntryHasher::GENESIS !== $head) {
            throw new \LogicException(\sprintf('The chain head of "%s" names entries that are missing: run audit:verify.', $auditTable));
        }

        if (null !== $start && EntryHasher::GENESIS === $head) {
            throw new \LogicException(\sprintf('The chain head of "%s" is missing although entries are chained: run audit:verify.', $auditTable));
        }

        $toLink = null === $start ? 0 : $this->walk($connection, $auditTable, $start, $batchSize, $head, stopAtHead: true);
        // and every old entry can be hashed, so that a run is not stopped by one once the adoption is recorded
        if (null !== $firstOld) {
            $after = $firstOld - 1;
            do {
                $rows = $this->rows($connection, $auditTable, $after, $lastOld, $batchSize);
                foreach ($rows as $row) {
                    $this->hash($row, EntryHasher::GENESIS, $auditTable);
                    $after = (int) self::int($row['id']);
                }
            } while (\count($rows) === $batchSize);
        }

        // on a resumed run, the old entries that the interrupted one chained, before the first old entry left: checked
        // as a chain from the genesis, so that the run does not go on after entries changed meanwhile
        $previous = $this->chainedOldEntries($connection, $auditTable, ($firstOld ?? $lastOld + 1) - 1, $batchSize);

        if ($dryRun) {
            return [$old, $toLink];
        }

        if (null === $adoption) {
            $connection->transaction(function () use ($connection, $auditTable, $lastOld): void {
                $this->provider->newChainHeads()->lock($connection, [$auditTable]);
                // a checkpoint written since the check above, or an adoption started by another process
                $this->assertNoCheckpoint($connection, $auditTable);
                if (null !== $this->adoption($connection, $auditTable)) {
                    throw new \LogicException(\sprintf('An adoption of the old entries of "%s" was started by another process meanwhile: run the command again once it is finished.', $auditTable));
                }

                // or one finished meanwhile: it chained the old entries, the last one included (the first one left, read
                // after the last, can be none by then), and linked the others after them
                if ($connection->table($auditTable)->where('id', '=', $lastOld)->whereNotNull('hash')->exists()) {
                    throw new \LogicException(\sprintf('The old entries of "%s" were adopted by another process meanwhile: run audit:verify to check its chain.', $auditTable));
                }

                $connection->table($this->configuration->getChainTableName())->where('audit_table', '=', $auditTable)->update(['adoption' => $lastOld]);
            });
        }

        if (null !== $firstOld) {
            $after = $firstOld - 1;
            do {
                $count = 0;
                $connection->transaction(function () use ($connection, $auditTable, $lastOld, $batchSize, &$after, &$previous, &$count): void {
                    if ('sqlite' === $connection->getDriverName()) {
                        // the write lock first: a transaction that reads, then writes, is refused at once (SQLITE_BUSY,
                        // whatever the busy timeout) when another connection wrote since its read
                        $connection->table($this->configuration->getChainTableName())->where('audit_table', '=', $auditTable)->update(['adoption' => new Expression('adoption')]);
                    }

                    $before = $after;
                    $follows = $previous;
                    foreach ($this->rows($connection, $auditTable, $after, $lastOld, $batchSize) as $row) {
                        $hash = $this->hash($row, $previous, $auditTable);
                        $id = (int) self::int($row['id']);
                        if (1 !== $connection->table($auditTable)->where('id', '=', $id)->whereNull('hash')->update(['hash' => $hash, 'previous_hash' => $previous])) {
                            throw new \LogicException(\sprintf('Entry #%d of "%s" was chained by another process: run the command again.', $id, $auditTable));
                        }

                        $previous = $hash;
                        $after = $id;
                        ++$count;
                    }

                    // still in progress: an abandon (by another process) either committed before, and this batch is
                    // rolled back, or waits for this commit, and unchains this batch too, or the database stops one of
                    // the two (a deadlock: the abandon locks the head, then these entries). The row is locked until the
                    // commit only, so the application is not held
                    $this->assertAdoption($connection, $auditTable, $lastOld, lock: true);
                    // and the entry before the batch still has the hash it follows: an abandon unchains the old entries
                    // from the last one down, the adoption recorded until it is done
                    $this->assertChainedUpTo($connection, $auditTable, $before, $follows);
                });
            } while ($count === $batchSize);
        }

        $linked = $connection->transaction(fn (): int => $this->link($connection, $auditTable, $lastOld, $previous, $batchSize));

        return [$old, $linked];
    }

    /**
     * Abandons an adoption in progress (interrupted, or refused once recorded): the old entries it chained are
     * unchained again, from the last one down, by batches with the head locked (the writes to the table wait for one
     * batch at a time), then the adoption is cleared. The old entries left chained stay a chain from the genesis: an
     * abandon interrupted goes on when it runs again. Returns the number of entries unchained, null without adoption
     * in progress.
     */
    public function abandon(Connection $connection, string $auditTable, int $batchSize = self::BATCH_SIZE): ?int
    {
        if ($batchSize < 1) {
            throw new \LogicException('The batch size must be at least 1.');
        }

        if (null === $this->adoption($connection, $auditTable)) {
            return null;
        }

        $unchained = null;
        do {
            $count = $connection->transaction(function () use ($connection, $auditTable, $batchSize): ?int {
                $this->provider->newChainHeads()->lock($connection, [$auditTable]);
                $adoption = $this->adoption($connection, $auditTable);
                if (null === $adoption) {
                    // finished (or abandoned) meanwhile
                    return null;
                }

                // only the adoption chains the entries up to the last old one: the link, which moves the head, clears it
                $ids = $connection->table($auditTable)->where('id', '<=', $adoption)->whereNotNull('hash')->orderByDesc('id')->limit($batchSize)->pluck('id')->all();
                if ([] === $ids) {
                    $connection->table($this->configuration->getChainTableName())->where('audit_table', '=', $auditTable)->update(['adoption' => null]);

                    return 0;
                }

                // by range (the head is locked: no entry is chained below the adoption meanwhile), not by a list of ids,
                // which a large batch would take over the limit of bound parameters
                return $connection->table($auditTable)
                    ->where('id', '>=', min(\array_map(\intval(...), $ids)))
                    ->where('id', '<=', $adoption)
                    ->whereNotNull('hash')
                    ->update(['hash' => null, 'previous_hash' => null])
                ;
            });
            $unchained = null === $count ? $unchained : (int) $unchained + $count;
        } while (null !== $count && 0 !== $count);

        return $unchained;
    }

    /**
     * Links the entries chained since the activation after the last old entry, with the head locked, then clears the
     * adoption.
     *
     * @throws \LogicException when their chain is broken, the head does not end it, or a checkpoint was written
     */
    private function link(Connection $connection, string $auditTable, int $lastOld, string $previous, int $batchSize): int
    {
        $chainHeads = $this->provider->newChainHeads();
        $chainHeads->lock($connection, [$auditTable]);
        $this->assertNoCheckpoint($connection, $auditTable);
        $this->assertAdoption($connection, $auditTable, $lastOld);
        // the last old entry still chained as this run chained it: an abandon unchains from it down
        $this->assertChainedUpTo($connection, $auditTable, $lastOld, $previous);
        $head = $this->head($connection, $auditTable);

        $linked = 0;
        $start = $this->chainStart($connection, $auditTable, $lastOld);
        if (null === $start) {
            // no entry since the activation: the chain ends with the last old entry
            if (EntryHasher::GENESIS !== $head) {
                throw new \LogicException(\sprintf('The chain head of "%s" names entries that are missing: run audit:verify.', $auditTable));
            }
        } else {
            $linked = $this->walk($connection, $auditTable, $start, $batchSize, $head, function (array $row) use ($connection, $auditTable, &$previous): void {
                $linkedHash = $this->hash($row, $previous, $auditTable);
                $connection->table($auditTable)->where('id', '=', self::int($row['id']))->update(['hash' => $linkedHash, 'previous_hash' => $previous]);
                $previous = $linkedHash;
            });
        }

        $chainHeads->move($connection, $auditTable, $previous);
        $chainHeads->save();
        $connection->table($this->configuration->getChainTableName())->where('audit_table', '=', $auditTable)->update(['adoption' => null]);

        return $linked;
    }

    /**
     * @throws \LogicException when the table has a checkpoint
     */
    private function assertNoCheckpoint(Connection $connection, string $auditTable): void
    {
        if ($connection->table($this->configuration->getCheckpointTableName())->where('audit_table', '=', $auditTable)->exists()) {
            throw new \LogicException(\sprintf('"%s" has checkpoints: adopting its old entries would change the hashes they name. Adopt a table right after chaining it, before its first checkpoint.', $auditTable));
        }
    }

    /**
     * Walks the chain that starts at $start, checking each entry (a chain from the genesis, ending with $head: at it
     * with $stopAtHead, at the last entry otherwise), and calls $each with each entry once checked. Returns the number
     * of entries.
     *
     * @param null|callable(array<string, mixed>): void $each
     *
     * @throws \LogicException when the chain is broken
     */
    private function walk(Connection $connection, string $auditTable, int $start, int $batchSize, string $head, ?callable $each = null, bool $stopAtHead = false): int
    {
        $expected = EntryHasher::GENESIS;
        $count = 0;
        $after = $start - 1;
        do {
            $rows = $this->rows($connection, $auditTable, $after, null, $batchSize);
            foreach ($rows as $row) {
                // the head not locked: the entries written after it was read continue the chain after it
                if ($stopAtHead && $head === $expected) {
                    break 2;
                }

                $hash = $this->follows($row, $expected, $auditTable) ?? throw new \LogicException(\sprintf('The chain of "%s" is broken at entry #%s: run audit:verify, adopting would hide it.', $auditTable, self::int($row['id']) ?? '?'));
                if (null !== $each) {
                    $each($row);
                }

                $expected = $hash;
                $after = (int) self::int($row['id']);
                ++$count;
            }
        } while (\count($rows) === $batchSize);

        if ($head !== $expected) {
            throw new \LogicException(\sprintf('The chain of "%s" does not end with the hash of its head: run audit:verify, adopting would hide it.', $auditTable));
        }

        return $count;
    }

    /**
     * The last old entry of the adoption in progress, null when there is none.
     */
    private function adoption(Connection $connection, string $auditTable, bool $lock = false): ?int
    {
        // a locking read sees the last committed value, whatever the isolation level (SQLite, which has one writer at a
        // time, has no lock clause: its grammar leaves it out)
        $query = $connection->table($this->configuration->getChainTableName())->where('audit_table', '=', $auditTable);
        if ($lock) {
            $query->lockForUpdate();
        }

        return self::int($query->value('adoption'));
    }

    /**
     * @throws \LogicException when the adoption was abandoned (or finished) by another process
     */
    private function assertAdoption(Connection $connection, string $auditTable, int $lastOld, bool $lock = false): void
    {
        if ($lastOld !== $this->adoption($connection, $auditTable, $lock)) {
            throw new \LogicException(\sprintf('The adoption of the old entries of "%s" was abandoned or finished by another process: run audit:verify.', $auditTable));
        }
    }

    /**
     * @throws \LogicException when the last entry up to $id (the genesis when there is none) does not have the hash
     *                         $expected: an abandon (by another process) unchained it
     */
    private function assertChainedUpTo(Connection $connection, string $auditTable, int $id, string $expected): void
    {
        // a locking read: the latest committed hash, not the snapshot of the transaction (MySQL and MariaDB in
        // REPEATABLE READ), in which an abandon committed since the batch read is not seen
        $last = $connection->table($auditTable)->where('id', '<=', $id)->orderByDesc('id')->lockForUpdate()->first(['hash']);
        $hash = EntryHasher::GENESIS;
        if (null !== $last) {
            $value = ((array) $last)['hash'] ?? null;
            $hash = \is_string($value) ? mb_trim($value) : '';
        }

        if ($expected !== $hash) {
            throw new \LogicException(\sprintf('The old entries of "%s" chained by this adoption were unchained by another process (an abandon): run audit:verify.', $auditTable));
        }
    }

    /**
     * @param array<string, mixed> $row
     *
     * @throws \LogicException when the entry cannot be read
     */
    private function hash(array $row, string $previous, string $auditTable): string
    {
        try {
            return EntryHasher::hash($row, $previous);
        } catch (InvalidArgumentException $invalidArgumentException) {
            throw new \LogicException(\sprintf('Entry #%s of "%s" cannot be hashed (%s): run audit:verify.', self::int($row['id'] ?? null) ?? '?', $auditTable, $invalidArgumentException->getMessage()), 0, $invalidArgumentException);
        }
    }

    /**
     * The hash of the chain head of the table, the genesis when it has none yet.
     */
    private function head(Connection $connection, string $auditTable): string
    {
        $head = $connection->table($this->configuration->getChainTableName())->where('audit_table', '=', $auditTable)->value('hash');

        return \is_string($head) ? mb_trim($head) : EntryHasher::GENESIS;
    }

    /**
     * The first entry of the chain started at the activation: the first entry after the old ones.
     */
    private function chainStart(Connection $connection, string $auditTable, int $lastOld): ?int
    {
        return self::int($connection->table($auditTable)->where('id', '>', $lastOld)->min('id'));
    }

    /**
     * Checks the entries up to $lastId (the old entries chained by an interrupted run) as a chain from the genesis, and
     * returns the hash of the last one: the genesis when there is none.
     *
     * @throws \LogicException when they were changed since they were chained
     */
    private function chainedOldEntries(Connection $connection, string $auditTable, int $lastId, int $batchSize): string
    {
        $expected = EntryHasher::GENESIS;
        $after = 0;
        do {
            $rows = $this->rows($connection, $auditTable, $after, $lastId, $batchSize);
            foreach ($rows as $row) {
                $expected = $this->follows($row, $expected, $auditTable) ?? throw new \LogicException(\sprintf('The old entries of "%s" chained by the interrupted adoption were changed (at entry #%s): run audit:verify, then audit:integrity:adopt --abandon.', $auditTable, self::int($row['id']) ?? '?'));
                $after = (int) self::int($row['id']);
            }
        } while (\count($rows) === $batchSize);

        return $expected;
    }

    /**
     * The hash of an entry chained after $expected whose content gives its hash, null otherwise.
     *
     * @param array<string, mixed> $row
     *
     * @throws \LogicException when the entry cannot be read
     */
    private function follows(array $row, string $expected, string $auditTable): ?string
    {
        $hash = \is_string($row['hash'] ?? null) ? mb_trim($row['hash']) : '';
        $previous = \is_string($row['previous_hash'] ?? null) ? mb_trim($row['previous_hash']) : '';

        return $previous === $expected && $this->hash($row, $previous, $auditTable) === $hash ? $hash : null;
    }

    /**
     * Up to $limit entries after $afterId (up to $lastId), in id order.
     *
     * @return list<array<string, mixed>>
     */
    private function rows(Connection $connection, string $auditTable, int $afterId, ?int $lastId, int $limit): array
    {
        // every column: the legacy ones, which Entry::fromArray() reads, are hashed when they hold a value
        $query = $connection->table($auditTable)
            ->select('*')
            ->where('id', '>', $afterId)
            ->orderBy('id')
            ->limit($limit)
        ;
        if (null !== $lastId) {
            $query->where('id', '<=', $lastId);
        }

        $rows = [];
        foreach ($query->get() as $row) {
            /** @var array<string, mixed> $row */
            $row = array_change_key_case((array) $row);
            $rows[] = $row;
        }

        return $rows;
    }

    private static function int(mixed $value): ?int
    {
        return is_numeric($value) ? (int) $value : null;
    }
}
