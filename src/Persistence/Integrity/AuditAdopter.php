<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Eloquent\Persistence\Integrity;

use DH\Auditor\Integrity\EntryHasher;
use DH\Auditor\Provider\Eloquent\Configuration;
use DH\Auditor\Provider\Eloquent\EloquentProvider;
use DH\Auditor\Provider\Eloquent\Tests\Persistence\Integrity\IntegrityManagerTest;
use Illuminate\Database\Connection;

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
        $adoption = self::int($connection->table($this->configuration->getChainTableName())->where('audit_table', '=', $auditTable)->value('adoption'));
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
        // with the head (or there are none, and the head is at the genesis); the application keeps writing after it
        $head = $this->head($connection, $auditTable);
        $start = $this->chainStart($connection, $auditTable, $lastOld);
        $toLink = null === $start ? 0 : $this->walk($connection, $auditTable, $start, $batchSize, $head, stopAtHead: true);
        if (null === $start && EntryHasher::GENESIS !== $head) {
            throw new \LogicException(\sprintf('The chain head of "%s" names entries that are missing: run audit:verify.', $auditTable));
        }

        if ($dryRun) {
            return [$old, $toLink];
        }

        if (null === $adoption) {
            $connection->transaction(function () use ($connection, $auditTable, $lastOld): void {
                $this->provider->newChainHeads()->lock($connection, [$auditTable]);
                // a checkpoint written since the check above
                $this->assertNoCheckpoint($connection, $auditTable);
                $connection->table($this->configuration->getChainTableName())->where('audit_table', '=', $auditTable)->update(['adoption' => $lastOld]);
            });
        }

        // the entries chained by an interrupted run, before the first old entry left
        $previous = $this->hashBefore($connection, $auditTable, $firstOld ?? $lastOld + 1) ?? EntryHasher::GENESIS;
        if (null !== $firstOld) {
            $after = $firstOld - 1;
            do {
                $count = 0;
                $connection->transaction(function () use ($connection, $auditTable, $lastOld, $batchSize, &$after, &$previous, &$count): void {
                    foreach ($this->rows($connection, $auditTable, $after, $lastOld, $batchSize) as $row) {
                        $hash = EntryHasher::hash($row, $previous);
                        $id = (int) self::int($row['id']);
                        if (1 !== $connection->table($auditTable)->where('id', '=', $id)->whereNull('hash')->update(['hash' => $hash, 'previous_hash' => $previous])) {
                            throw new \LogicException(\sprintf('Entry #%d of "%s" was chained by another process: run the command again.', $id, $auditTable));
                        }

                        $previous = $hash;
                        $after = $id;
                        ++$count;
                    }
                });
            } while ($count === $batchSize);
        }

        $linked = $connection->transaction(fn (): int => $this->link($connection, $auditTable, $lastOld, $previous, $batchSize));

        return [$old, $linked];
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
        $head = $this->head($connection, $auditTable);

        $linked = 0;
        $start = $this->chainStart($connection, $auditTable, $lastOld);
        if (null === $start) {
            // no entry since the activation: the chain ends with the last old entry
            if (EntryHasher::GENESIS !== $head) {
                throw new \LogicException(\sprintf('The chain head of "%s" names entries that are missing: run audit:verify.', $auditTable));
            }
        } else {
            $linked = $this->walk($connection, $auditTable, $start, $batchSize, $head, static function (array $row) use ($connection, $auditTable, &$previous): void {
                $linkedHash = EntryHasher::hash($row, $previous);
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

                $hash = \is_string($row['hash'] ?? null) ? mb_trim($row['hash']) : '';
                $previous = \is_string($row['previous_hash'] ?? null) ? mb_trim($row['previous_hash']) : '';
                if ($previous !== $expected || EntryHasher::hash($row, $previous) !== $hash) {
                    throw new \LogicException(\sprintf('The chain of "%s" is broken at entry #%s: run audit:verify, adopting would hide it.', $auditTable, self::int($row['id']) ?? '?'));
                }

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
     * The hash of the entry before $id, null when there is none (or it is not chained).
     */
    private function hashBefore(Connection $connection, string $auditTable, int $id): ?string
    {
        $hash = $connection->table($auditTable)->where('id', '<', $id)->orderByDesc('id')->limit(1)->value('hash');

        return \is_string($hash) && EntryHasher::isHash(mb_trim($hash)) ? mb_trim($hash) : null;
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
