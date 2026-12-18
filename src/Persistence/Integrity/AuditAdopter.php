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
 * (`transaction_hash`, `blame_user`…) are not covered: the hash covers the columns of schema v2.
 *
 * 1. The old entries are chained from the genesis in id order, by batches, one transaction each, without locking the
 *    chain head: the application keeps writing. An interrupted run goes on where it stopped.
 * 2. With the head locked, in one transaction, the entries chained since the activation are linked again after the
 *    last old entry (each checked first: a broken chain is refused, not laundered), and the head is moved.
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

        if ($connection->table($this->configuration->getCheckpointTableName())->where('audit_table', '=', $auditTable)->exists()) {
            throw new \LogicException(\sprintf('"%s" has checkpoints: adopting its old entries would change the hashes they name. Adopt a table right after chaining it, before its first checkpoint.', $auditTable));
        }

        $lastOld = self::int($connection->table($auditTable)->whereNull('hash')->max('id'));
        $old = 0;
        $previous = EntryHasher::GENESIS;
        if (null !== $lastOld) {
            $firstOld = (int) self::int($connection->table($auditTable)->whereNull('hash')->min('id'));
            if ($connection->table($auditTable)->whereNotNull('hash')->where('id', '>', $firstOld)->where('id', '<', $lastOld)->exists()) {
                throw new \LogicException(\sprintf('Entries of "%s" written after its chain started are not chained (up to #%d): run audit:verify.', $auditTable, $lastOld));
            }

            $old = $connection->table($auditTable)->whereNull('hash')->count();

            // checked before anything is written: the entries after the old ones must be a chain from the genesis
            // that ends with the head (or there are none, and the head is at the genesis)
            $start = $this->chainStart($connection, $auditTable, $lastOld);
            $toLink = null === $start ? 0 : $this->walk($connection, $auditTable, $start, $batchSize, $this->head($connection, $auditTable));
            if (null === $start && EntryHasher::GENESIS !== $this->head($connection, $auditTable)) {
                throw new \LogicException(\sprintf('Entries of "%s" written after its chain started are not chained (up to #%d): run audit:verify.', $auditTable, $lastOld));
            }

            if ($dryRun) {
                return [$old, $toLink];
            }

            // the entries chained by an interrupted run, before the first old entry left
            $previous = $this->hashBefore($connection, $auditTable, $firstOld) ?? EntryHasher::GENESIS;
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

        $linked = $dryRun
            ? $this->countToLink($connection, $auditTable, $batchSize)
            : $connection->transaction(fn (): int => $this->link($connection, $auditTable, $lastOld, $previous, $batchSize));

        return [$old, $linked];
    }

    /**
     * Links the entries chained since the activation after the last old entry, with the head locked.
     *
     * @throws \LogicException when their chain is broken, or the head does not end it
     */
    private function link(Connection $connection, string $auditTable, ?int $lastOld, string $previous, int $batchSize): int
    {
        $chainHeads = $this->provider->newChainHeads();
        $chainHeads->lock($connection, [$auditTable]);
        $head = $this->head($connection, $auditTable);

        $start = $this->chainStart($connection, $auditTable, $lastOld);
        if (null === $start) {
            // no entry since the activation: the chain ends with the last old entry
            if (null === $lastOld) {
                return 0;
            }

            if (EntryHasher::GENESIS !== $head) {
                throw new \LogicException(\sprintf('The chain head of "%s" names entries that are missing: run audit:verify.', $auditTable));
            }

            $chainHeads->move($connection, $auditTable, $previous);
            $chainHeads->save();

            return 0;
        }

        $previous = null === $lastOld ? ($this->hashBefore($connection, $auditTable, $start) ?? EntryHasher::GENESIS) : $previous;
        $linked = $this->walk($connection, $auditTable, $start, $batchSize, $head, static function (array $row) use ($connection, $auditTable, &$previous): void {
            $linkedHash = EntryHasher::hash($row, $previous);
            $connection->table($auditTable)->where('id', '=', self::int($row['id']))->update(['hash' => $linkedHash, 'previous_hash' => $previous]);
            $previous = $linkedHash;
        });

        $chainHeads->move($connection, $auditTable, $previous);
        $chainHeads->save();

        return $linked;
    }

    /**
     * Walks the chain that starts at $start, checking each entry (a chain from the genesis, ending with $head), and
     * calls $each with each entry once checked. Returns the number of entries.
     *
     * @param null|callable(array<string, mixed>): void $each
     *
     * @throws \LogicException when the chain is broken
     */
    private function walk(Connection $connection, string $auditTable, int $start, int $batchSize, string $head, ?callable $each = null): int
    {
        $expected = EntryHasher::GENESIS;
        $count = 0;
        $after = $start - 1;
        do {
            $rows = $this->rows($connection, $auditTable, $after, null, $batchSize);
            foreach ($rows as $row) {
                $hash = \is_string($row['hash'] ?? null) ? mb_trim($row['hash']) : '';
                $previous = \is_string($row['previous_hash'] ?? null) ? mb_trim($row['previous_hash']) : '';
                if ($previous !== $expected || !EntryHasher::isHash($hash) || EntryHasher::hash($row, $previous) !== $hash) {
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
     * The first entry of the chain started at the activation: the first entry after the old ones, or, once they are
     * all chained, the last one that follows the genesis (null when it is the first entry of the table: one chain).
     */
    private function chainStart(Connection $connection, string $auditTable, ?int $lastOld): ?int
    {
        if (null !== $lastOld) {
            return self::int($connection->table($auditTable)->where('id', '>', $lastOld)->min('id'));
        }

        $start = self::int($connection->table($auditTable)->where('previous_hash', '=', EntryHasher::GENESIS)->max('id'));
        $first = self::int($connection->table($auditTable)->min('id'));

        return null === $start || $start === $first ? null : $start;
    }

    private function countToLink(Connection $connection, string $auditTable, int $batchSize): int
    {
        $start = $this->chainStart($connection, $auditTable, null);

        return null === $start ? 0 : $this->walk($connection, $auditTable, $start, $batchSize, $this->head($connection, $auditTable));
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
