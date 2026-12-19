<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Eloquent\Persistence\Integrity;

use DH\Auditor\Event\CheckpointCreatedEvent;
use DH\Auditor\Exception\CheckpointDispatchException;
use DH\Auditor\Exception\InvalidArgumentException;
use DH\Auditor\Exception\TimestampException;
use DH\Auditor\Integrity\ChainVerifier;
use DH\Auditor\Integrity\Checkpoint;
use DH\Auditor\Integrity\CheckpointKind;
use DH\Auditor\Integrity\CheckpointSigner;
use DH\Auditor\Integrity\EntryHasher;
use DH\Auditor\Integrity\IntegrityReport;
use DH\Auditor\Integrity\Timestamp\TimestampAuthorityInterface;
use DH\Auditor\Integrity\Violation;
use DH\Auditor\Integrity\ViolationKind;
use DH\Auditor\Provider\Eloquent\Configuration;
use DH\Auditor\Provider\Eloquent\EloquentProvider;
use DH\Auditor\Provider\Eloquent\Tests\Persistence\Integrity\IntegrityManagerTest;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;

/**
 * Verifies the chained audit tables and writes their checkpoints (seals, prunes, redactions); a public service for
 * the commands of an integration (auditor-laravel).
 *
 * A checkpoint is written with the chain head of its table locked, in a database transaction of the storage
 * connection: the entry it is about cannot change meanwhile, and two checkpoints of a table are never written at the
 * same time. CheckpointCreatedEvent is dispatched once that transaction is committed.
 *
 * @see IntegrityManagerTest
 */
final readonly class IntegrityManager
{
    /**
     * Entries read per query by verify().
     */
    public const int PAGE_SIZE = 1_000;

    /**
     * Verifications of a table at most, while its chain head or its adoption changes under a verification that fails.
     */
    public const int VERIFY_ATTEMPTS = 3;

    private Configuration $configuration;

    public function __construct(private EloquentProvider $provider)
    {
        $configuration = $provider->getConfiguration();
        \assert($configuration instanceof Configuration);   // helps PHPStan
        $this->configuration = $configuration;
    }

    /**
     * The chained audit tables, with their storage connection and their models, by table name; restricted to the
     * tables of the given models (FQCN) when there are some. A name that two storages both have is listed once, with
     * the connection of the first: the methods that read the table refuse it (see assertDistinctTableNames()).
     *
     * @param list<string> $entities
     *
     * @return array<string, array{Connection, list<string>}>
     *
     * @throws InvalidArgumentException when one of the given models has no chained audit table
     */
    public function getChainedTables(array $entities = []): array
    {
        [$tables] = $this->collectChainedTables();
        if ([] === $entities) {
            ksort($tables, SORT_STRING);

            return $tables;
        }

        $selected = [];
        foreach ($entities as $entity) {
            $found = array_filter($tables, static fn (array $table): bool => \in_array($entity, $table[1], true));
            if ([] === $found) {
                throw new InvalidArgumentException(\sprintf('Model "%s" has no chained audit table: it is not audited, or its "integrity" option is off.', $entity));
            }

            $selected += $found;
        }

        ksort($selected, SORT_STRING);

        return $selected;
    }

    /**
     * Verifies the chain of an audit table and its checkpoints: from its start, or from its last seal; and against
     * the copy of the checkpoints kept outside the database when one is given (of every table, see
     * NdjsonCheckpointLog).
     *
     * The head is read first: entries written during the verification continue the chain after it. An adoption of the
     * old entries (see AuditAdopter) rewrites hashes: a verification that finds a broken link, an unchained entry or a
     * head mismatch while the head or the adoption changed under it is run again, from the start (VERIFY_ATTEMPTS at
     * most).
     *
     * @param null|list<Checkpoint> $anchored
     */
    public function verify(string $auditTable, bool $fromLastSeal = false, ?array $anchored = null): IntegrityReport
    {
        $connection = $this->connection($auditTable);
        for ($attempt = 1;; ++$attempt) {
            $chain = $this->chain($connection, $auditTable);
            $report = $this->verifyChain($connection, $auditTable, $chain, $fromLastSeal, $anchored);
            if ($attempt >= self::VERIFY_ATTEMPTS || !self::mayBeAnAdoptionRace($report) || $this->chain($connection, $auditTable) === $chain) {
                return $report;
            }
        }
    }

    /**
     * Timestamps the checkpoints of an audit table that a configured authority has not timestamped yet, and stores
     * each timestamp as soon as it is obtained. The authorities are called outside any transaction: nothing waits on
     * them. Only the checkpoints that verify are timestamped (see ChainVerifier::timestampable()): the others are
     * reported. Returns the checkpoints timestamped and the failures (an authority that fails does not stop the
     * others, the next run tries again).
     *
     * @return array{list<Checkpoint>, list<TimestampException>}
     */
    public function timestamp(string $auditTable): array
    {
        $connection = $this->connection($auditTable);
        $authorities = $this->configuration->getTimestampAuthorities();
        if ([] === $authorities) {
            return [[], []];
        }

        [$checkpoints, $refused] = new ChainVerifier($this->configuration->getCheckpointSigner())->timestampable($auditTable, $this->getCheckpoints($auditTable));
        $timestamped = [];
        $failures = array_map(static fn (string $message): TimestampException => new TimestampException($message), $refused);
        foreach ($authorities as $authority) {
            try {
                foreach ($checkpoints as $checkpoint) {
                    if (!$checkpoint->isTimestampedBy($authority->getName())) {
                        $timestamped[] = $this->addTimestamp($connection, $checkpoint, $authority);
                    }
                }
            } catch (TimestampException $timestampException) {
                // the authority is likely down (or cannot be built): the next run tries again, the others go on
                $failures[] = $timestampException;
            }
        }

        return [$timestamped, $failures];
    }

    /**
     * Chains the entries written before the audit table was chained (see AuditAdopter).
     *
     * @return array{int, int} the number of old entries chained and of entries linked again after them (to chain and
     *                         to link again, with $dryRun)
     *
     * @throws \LogicException when the table cannot be adopted (it has checkpoints, its chain is broken…)
     */
    public function adopt(string $auditTable, int $batchSize = AuditAdopter::BATCH_SIZE, bool $dryRun = false): array
    {
        return new AuditAdopter($this->provider, $this->configuration)->adopt($this->connection($auditTable), $auditTable, $batchSize, $dryRun);
    }

    /**
     * Whether an adoption of the old entries of an audit table is in progress (see AuditAdopter): no checkpoint can be
     * written until it is finished or abandoned.
     */
    public function hasAdoptionInProgress(string $auditTable): bool
    {
        return null !== $this->chain($this->connection($auditTable), $auditTable)[1];
    }

    /**
     * Abandons the adoption in progress of an audit table (see AuditAdopter): the old entries it chained are unchained
     * again, by batches of $batchSize. Returns the number of entries unchained, null when no adoption is in progress.
     */
    public function abandonAdoption(string $auditTable, int $batchSize = AuditAdopter::BATCH_SIZE): ?int
    {
        return new AuditAdopter($this->provider, $this->configuration)->abandon($this->connection($auditTable), $auditTable, $batchSize);
    }

    /**
     * Refuses to seal without signing key: anyone could write an unsigned seal.
     *
     * @throws \LogicException
     */
    public function assertCanSeal(): void
    {
        $signer = $this->configuration->getCheckpointSigner();
        if (!$signer instanceof CheckpointSigner || !$signer->canSign()) {
            throw new \LogicException('Sealing an audit table needs the "integrity_signing_key" option: an unsigned seal proves nothing.');
        }
    }

    /**
     * Seals the last entry of an audit table: a signed checkpoint of its id and hash. Returns null when the last
     * checkpoint of the table already seals it.
     *
     * @throws \LogicException             without signing key (anyone could write an unsigned seal), or while an
     *                                     adoption is in progress
     * @throws CheckpointDispatchException when a listener of CheckpointCreatedEvent fails: the checkpoint is stored
     */
    public function seal(string $auditTable): ?Checkpoint
    {
        $this->assertCanSeal();

        return $this->write($auditTable, function (Connection $connection, string $head, ?Checkpoint $last) use ($auditTable): ?Checkpoint {
            $entry = $this->row($connection->table($auditTable)->select(['id', 'hash'])->whereNotNull('hash')->orderByDesc('id')->first());
            $entryId = null === $entry ? null : $this->int($entry['id']);
            $entryHash = null === $entry ? $head : $this->hash($entry['hash']);

            if ($last instanceof Checkpoint && CheckpointKind::Seal === $last->kind && $last->entryId === $entryId && $last->entryHash === $entryHash) {
                return null;
            }

            return new Checkpoint($auditTable, CheckpointKind::Seal, $entryId, $entryHash, $last?->hash(), $this->now());
        });
    }

    /**
     * Records that an entry was redacted (e.g. personal data erased): a checkpoint of its hash as written and of the
     * hash of its content now, so that the verification tells this change from a tampering. The chain is not rewritten.
     *
     * @throws InvalidArgumentException    when the entry does not exist or is not chained
     * @throws \LogicException             while an adoption is in progress
     * @throws CheckpointDispatchException when a listener of CheckpointCreatedEvent fails: the checkpoint is stored
     */
    public function recordRedaction(string $auditTable, int $entryId): Checkpoint
    {
        $checkpoint = $this->write($auditTable, function (Connection $connection, string $head, ?Checkpoint $last) use ($auditTable, $entryId): Checkpoint {
            // every column: the legacy ones, which Entry::fromArray() reads, are hashed when they hold a value
            $entry = $this->row($connection->table($auditTable)->select('*')->where('id', '=', $entryId)->first());
            $hash = null === $entry ? '' : $this->hash($entry['hash']);
            $previous = null === $entry ? '' : $this->hash($entry['previous_hash']);
            if (null === $entry || !EntryHasher::isHash($hash) || !EntryHasher::isHash($previous)) {
                throw new InvalidArgumentException(\sprintf('Entry #%d of "%s" does not exist or is not chained.', $entryId, $auditTable));
            }

            return new Checkpoint($auditTable, CheckpointKind::Redaction, $entryId, $hash, $last?->hash(), $this->now(), [
                'redacted_hash' => EntryHasher::hash($entry, $previous),
            ]);
        });
        \assert($checkpoint instanceof Checkpoint);

        return $checkpoint;
    }

    /**
     * Deletes the start of the chain of an audit table up to the first entry not matched by $condition (constraints
     * added to a query of the table), so that the chain stays whole, and records it with a prune checkpoint. Returns
     * the number of deleted entries and the statements, bindings inlined.
     *
     * @internal used by RetentionPruner
     *
     * @param \Closure(Builder): mixed $condition
     *
     * @return array{int, list<string>}
     *
     * @throws \LogicException             while an adoption is in progress
     * @throws CheckpointDispatchException when a listener of CheckpointCreatedEvent fails: the checkpoint is stored, the
     *                                     entries deleted (the statements run are in the exception)
     */
    public function prunePrefix(string $auditTable, \Closure $condition, bool $dryRun = false): array
    {
        $connection = $this->connection($auditTable);

        // every entry of the prefix matches the condition: the whole table when none is kept
        /** @return array{?int, \Closure(): Builder} the first entry kept, and the query of the prefix */
        $prefixOf = static function (Connection $connection) use ($auditTable, $condition): array {
            $firstKept = $connection->table($auditTable)->whereNot($condition)->min('id');
            $firstKept = is_numeric($firstKept) ? (int) $firstKept : null;

            return [$firstKept, static fn (): Builder => null === $firstKept ? $connection->table($auditTable) : $connection->table($auditTable)->where('id', '<', $firstKept)];
        };

        if ($dryRun) {
            // the statement the real run would execute now, or its refusal
            if ($this->hasAdoptionInProgress($auditTable)) {
                throw self::adoptionInProgress($auditTable);
            }

            [, $query] = $prefixOf($connection);

            return [0, $query()->exists() ? [$this->sql($query(), true)] : []];
        }

        $result = [0, []];
        $build = function (Connection $connection, string $head, ?Checkpoint $last) use ($auditTable, $condition, $prefixOf, &$result): ?Checkpoint {
            [$firstKept, $prefix] = $prefixOf($connection);
            $lastDeleted = $this->row($prefix()->select(['id', 'hash'])->orderByDesc('id')->first());
            if (null === $lastDeleted) {
                return null;
            }

            $statement = $this->sql($prefix(), true);
            $deleted = $prefix()->delete();
            $result = [$deleted, [$statement]];

            // entries written before the table was chained start no chain: deleting them alone needs no checkpoint
            $lastHash = $this->hash($lastDeleted['hash']);
            if (!EntryHasher::isHash($lastHash)) {
                return null;
            }

            $matched = $connection->table($auditTable)->where($condition);

            return new Checkpoint($auditTable, CheckpointKind::Prune, $firstKept, $lastHash, $last?->hash(), $this->now(), [
                'deleted' => $deleted,
                'condition' => $this->where($matched),
            ]);
        };

        try {
            $this->write($auditTable, $build);
        } catch (CheckpointDispatchException $checkpointDispatchException) {
            // committed: the entries are deleted
            throw $checkpointDispatchException->withStatements($result[1]);
        }

        return $result;
    }

    /**
     * Every checkpoint of an audit table, in the order they were written.
     *
     * @return list<Checkpoint>
     */
    public function getCheckpoints(string $auditTable): array
    {
        $rows = $this->connection($auditTable)->table($this->configuration->getCheckpointTableName())
            ->where('audit_table', '=', $auditTable)
            ->orderBy('id')
            ->get()
        ;

        $checkpoints = [];
        foreach ($rows as $row) {
            $checkpoints[] = Checkpoint::fromRow(array_change_key_case((array) $row));
        }

        return $checkpoints;
    }

    /**
     * Refuses a chained audit table that two storages both have (names compared without case), or any such table
     * without $auditTable: the integrity commands, the checkpoints and their anchored copy name a chained table by its
     * name alone. Called by the schema update and by each method that reads a table.
     *
     * @throws InvalidArgumentException
     */
    public function assertDistinctTableNames(?string $auditTable = null): void
    {
        [, $clashes] = $this->collectChainedTables();
        self::assertNoClash($clashes, null === $auditTable ? array_keys($clashes) : [mb_strtolower($auditTable)]);
    }

    /**
     * The chained audit tables by name, and the names that two storages both have (lowercased, with a model of
     * each).
     *
     * @return array{array<string, array{Connection, list<string>}>, array<string, array{string, string, string}>}
     */
    private function collectChainedTables(): array
    {
        $tables = [];
        $firsts = [];
        $clashes = [];
        foreach ($this->configuration->getEntities() as $entity => $options) {
            $entity = (string) $entity;
            $auditTable = \is_array($options) ? ($options['computed_audit_table_name'] ?? null) : null;
            if (!\is_string($auditTable) || !$this->provider->hasAuditTable($entity) || !$this->configuration->isChainedAuditTable($auditTable)) {
                continue;
            }

            $connection = $this->provider->getStorageServiceForEntity($entity)->getConnection();
            // the checkpoints and their anchored copy compare the names without case
            $key = mb_strtolower($auditTable);
            if (isset($firsts[$key]) && $firsts[$key][0] !== $connection) {
                $clashes[$key] ??= [$firsts[$key][1], $entity, $auditTable];
            }

            $firsts[$key] ??= [$connection, $entity];

            $tables[$auditTable] ??= [$connection, []];
            $tables[$auditTable][1][] = $entity;
        }

        return [$tables, $clashes];
    }

    /**
     * @param array<string, array{string, string, string}> $clashes
     * @param list<string>                                 $keys    lowercased names
     *
     * @throws InvalidArgumentException
     */
    private static function assertNoClash(array $clashes, array $keys): void
    {
        foreach ($keys as $key) {
            if (isset($clashes[$key])) {
                throw new InvalidArgumentException(\sprintf('"%s" and "%s" have a chained audit table of the same name, "%s", in two storages: the integrity commands, the checkpoints and their anchored copy name a chained table by its name alone. Rename the table of one of them before turning integrity on.', $clashes[$key][0], $clashes[$key][1], $clashes[$key][2]));
            }
        }
    }

    /**
     * Whether the report has a violation that an adoption chaining, linking or unchaining entries during the
     * verification can cause.
     */
    private static function mayBeAnAdoptionRace(IntegrityReport $report): bool
    {
        return array_any($report->getViolations(), static fn (Violation $violation): bool => \in_array($violation->kind, [ViolationKind::BrokenLink, ViolationKind::HeadMismatch, ViolationKind::UnchainedEntry], true));
    }

    /**
     * @param array{?string, ?int}  $chain
     * @param null|list<Checkpoint> $anchored
     */
    private function verifyChain(Connection $connection, string $auditTable, array $chain, bool $fromLastSeal, ?array $anchored): IntegrityReport
    {
        [$head, $adoption] = $chain;
        $checkpoints = $this->getCheckpoints($auditTable);

        $from = null;
        if ($fromLastSeal) {
            foreach (array_reverse($checkpoints) as $checkpoint) {
                if (CheckpointKind::Seal === $checkpoint->kind && null !== $checkpoint->entryId) {
                    $from = $checkpoint;

                    break;
                }
            }
        }

        $report = new ChainVerifier($this->configuration->getCheckpointSigner(), $this->configuration->getTimestampVerifier())->verify(
            $auditTable,
            $this->entries($connection, $auditTable, $from instanceof Checkpoint ? (int) $from->entryId : 0),
            $checkpoints,
            $head,
            $from,
            $anchored,
            $adoption,
        );
        if (null !== $adoption) {
            $report->add(new Violation(ViolationKind::AdoptionInProgress, 'An adoption of the old entries is in progress (audit:integrity:adopt): until it is finished, those not chained yet are counted as written before integrity was enabled, and the entries chained since are verified as a chain of their own.'));
        }

        return $report;
    }

    /**
     * The refusal of a checkpoint (or of its dry run) while an adoption of the old entries of the table is in progress.
     */
    private static function adoptionInProgress(string $auditTable): \LogicException
    {
        return new \LogicException(\sprintf('An adoption of the old entries of "%s" is in progress: run audit:integrity:adopt again to finish it, then write its checkpoints.', $auditTable));
    }

    /**
     * Runs $build with the chain head of the table locked, signs and stores the checkpoint it returns, and dispatches
     * CheckpointCreatedEvent once committed.
     *
     * @param callable(Connection, string, ?Checkpoint): ?Checkpoint $build receives the head and the last checkpoint
     *
     * @throws InvalidArgumentException    when $build refuses
     * @throws \LogicException             while an adoption of the old entries of the table is in progress
     * @throws CheckpointDispatchException when a listener fails: the checkpoint is stored
     */
    private function write(string $auditTable, callable $build): ?Checkpoint
    {
        $connection = $this->connection($auditTable);

        /** @var ?Checkpoint $checkpoint */
        $checkpoint = $connection->transaction(function () use ($connection, $auditTable, $build): ?Checkpoint {
            $this->provider->newChainHeads()->lock($connection, [$auditTable]);
            [$head, $adoption] = $this->chain($connection, $auditTable);
            \assert(\is_string($head));
            // the hashes an adoption is rewriting: a checkpoint would name hashes about to change
            if (null !== $adoption) {
                throw self::adoptionInProgress($auditTable);
            }

            $checkpoints = $this->getCheckpoints($auditTable);
            $last = [] === $checkpoints ? null : $checkpoints[array_key_last($checkpoints)];
            $checkpoint = $build($connection, $head, $last);
            if (!$checkpoint instanceof Checkpoint) {
                return null;
            }

            $signer = $this->configuration->getCheckpointSigner();
            if ($signer instanceof CheckpointSigner && $signer->canSign()) {
                $checkpoint = $signer->sign($checkpoint);
            }

            $id = $connection->table($this->configuration->getCheckpointTableName())->insertGetId($checkpoint->toRow());

            return $checkpoint->withId(is_numeric($id) ? (int) $id : 0);
        });

        if ($checkpoint instanceof Checkpoint) {
            try {
                $this->provider->getAuditor()->getEventDispatcher()->dispatch(new CheckpointCreatedEvent($checkpoint));
            } catch (\Throwable $throwable) {
                throw new CheckpointDispatchException($checkpoint, $throwable);
            }
        }

        return $checkpoint;
    }

    /**
     * Stores a timestamp of $authority with the checkpoint, whatever another process adds meanwhile: the column is
     * replaced only if it still holds what was read (compared as stored, not as this version would write it).
     *
     * @throws TimestampException
     */
    private function addTimestamp(Connection $connection, Checkpoint $checkpoint, TimestampAuthorityInterface $authority): Checkpoint
    {
        $timestamp = $authority->timestamp($checkpoint->hash());
        $table = $this->configuration->getCheckpointTableName();

        for ($attempt = 0; $attempt < 5; ++$attempt) {
            $row = $this->row($connection->table($table)->where('id', '=', $checkpoint->id)->first());
            if (null === $row) {
                throw new TimestampException(\sprintf('Checkpoint #%s disappeared while it was timestamped.', $checkpoint->id ?? '?'));
            }

            $stored = Checkpoint::fromRow($row);
            if ($stored->hash() !== $checkpoint->hash()) {
                // the token covers the checkpoint as it was read: it would not prove the one stored now
                throw new TimestampException(\sprintf('Checkpoint #%s was changed while it was timestamped: run audit:verify.', $checkpoint->id ?? '?'));
            }

            if ($stored->isTimestampedBy($authority->getName())) {
                // another process timestamped it with this authority meanwhile
                return $stored;
            }

            $current = $row['timestamps'] ?? null;
            $updated = $stored->withTimestamp($timestamp);
            $query = $connection->table($table)->where('id', '=', $checkpoint->id);
            $query = \is_string($current) ? $query->where('timestamps', '=', $current) : $query->whereNull('timestamps');
            if (1 === $query->update(['timestamps' => $updated->timestampsColumn()])) {
                return $updated;
            }

            // another process changed the column between the read and the update: read it again
        }

        throw new TimestampException(\sprintf('Checkpoint #%s could not be updated with its timestamp.', $checkpoint->id ?? '?'));
    }

    /**
     * Entries of an audit table after $afterId, in id order, by pages.
     *
     * @return \Generator<int, array<string, mixed>>
     */
    private function entries(Connection $connection, string $auditTable, int $afterId): \Generator
    {
        do {
            // every column: the legacy ones, which Entry::fromArray() reads, are hashed when they hold a value
            $rows = $connection->table($auditTable)
                ->select('*')
                ->where('id', '>', $afterId)
                ->orderBy('id')
                ->limit(self::PAGE_SIZE)
                ->get()
            ;

            foreach ($rows as $row) {
                /** @var array<string, mixed> $row */
                $row = array_change_key_case((array) $row);
                $afterId = $this->int($row['id']);

                yield $row;
            }
        } while (self::PAGE_SIZE === \count($rows));
    }

    /**
     * The chain head of the table (null when it has none yet) and the last old entry of an adoption in progress.
     *
     * @return array{?string, ?int}
     */
    private function chain(Connection $connection, string $auditTable): array
    {
        $row = $this->row($connection->table($this->configuration->getChainTableName())->where('audit_table', '=', $auditTable)->first(['hash', 'adoption']));

        return [
            \is_string($row['hash'] ?? null) ? mb_trim($row['hash']) : null,
            is_numeric($row['adoption'] ?? null) ? (int) $row['adoption'] : null,
        ];
    }

    private function connection(string $auditTable): Connection
    {
        [$tables, $clashes] = $this->collectChainedTables();
        if (!isset($tables[$auditTable])) {
            throw new InvalidArgumentException(\sprintf('"%s" is not a chained audit table.', $auditTable));
        }

        self::assertNoClash($clashes, [mb_strtolower($auditTable)]);

        return $tables[$auditTable][0];
    }

    /**
     * @return null|array<string, mixed>
     */
    private function row(mixed $row): ?array
    {
        return null === $row ? null : array_change_key_case((array) $row);
    }

    private function int(mixed $value): int
    {
        \assert(is_numeric($value));

        return (int) $value;
    }

    private function hash(mixed $value): string
    {
        return \is_string($value) ? mb_trim($value) : '';
    }

    private function now(): \DateTimeImmutable
    {
        return new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
    }

    /**
     * The statement of a query, bindings inlined: a DELETE with $delete.
     */
    private function sql(Builder $query, bool $delete = false): string
    {
        $grammar = $query->getGrammar();
        $connection = $query->getConnection();
        \assert($connection instanceof Connection);

        return $delete
            ? $grammar->substituteBindingsIntoRawSql($grammar->compileDelete($query), $connection->prepareBindings($grammar->prepareBindingsForDelete($query->getRawBindings())))
            : $grammar->substituteBindingsIntoRawSql($grammar->compileSelect($query), $connection->prepareBindings($query->getBindings()));
    }

    /**
     * The WHERE clause of a query, bindings inlined.
     */
    private function where(Builder $query): string
    {
        $select = $this->sql($query);
        $position = mb_stripos($select, ' where ');

        return false === $position ? '' : mb_substr($select, $position + 7);
    }
}
