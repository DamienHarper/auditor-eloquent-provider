<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Eloquent\Auditing\Snapshot;

use DH\Auditor\Exception\InvalidArgumentException;
use DH\Auditor\Provider\Eloquent\Auditing\Integrity\ChainHeads;
use DH\Auditor\Provider\Eloquent\Auditing\Transaction\TransactionProcessor;
use DH\Auditor\Provider\Eloquent\EloquentProvider;
use DH\Auditor\Provider\Eloquent\Persistence\AuditInsertBuffer;
use DH\Auditor\Provider\Eloquent\Tests\Auditing\Snapshot\SnapshotterTest;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Symfony\Component\Uid\Ulid;

/**
 * Records the current state of existing models in their audit table, so that the history of a model that existed
 * before auditing was enabled starts with its state at that time.
 *
 * Each model gets an "insert" entry flagged with "snapshot": true, made of its stored attributes (foreign keys as
 * they are). The rows are read in batches, ordered by key, without the global scopes of the model (soft deleted
 * rows included); each batch is written in its own database transaction of the storage connection and shares one
 * transaction id.
 *
 * @see SnapshotterTest
 */
final readonly class Snapshotter
{
    public const int DEFAULT_BATCH_SIZE = 500;

    private TransactionProcessor $processor;

    public function __construct(private EloquentProvider $provider)
    {
        $this->processor = new TransactionProcessor($provider);
    }

    /**
     * Number of rows of the table of $entity, without its global scopes, whatever their audit history.
     *
     * @throws InvalidArgumentException when $entity is not an audited model
     */
    public function count(string $entity): int
    {
        return $this->query($entity)->count();
    }

    /**
     * Snapshots every row of the table of $entity, without its global scopes.
     *
     * Models that already have an audit entry are skipped unless $force is true. With $dryRun, nothing is written
     * and the result tells how many models would be snapshotted.
     *
     * @param positive-int                                     $batchSize
     * @param null|callable(int $read, int $snapshotted): void $onBatch   called after each batch with its own counts
     *
     * @throws InvalidArgumentException when $entity is not an audited model, or $batchSize < 1
     */
    public function snapshot(string $entity, int $batchSize = self::DEFAULT_BATCH_SIZE, bool $force = false, bool $dryRun = false, ?callable $onBatch = null): SnapshotResult
    {
        if ($batchSize < 1) {
            throw new InvalidArgumentException(\sprintf('The batch size must be at least 1, %d given.', $batchSize));
        }

        $query = $this->query($entity);
        $keyName = $query->getModel()->getKeyName();
        $key = $query->getModel()->getQualifiedKeyName();
        $storage = $this->provider->getStorageServiceForEntity($entity)->getConnection();

        $last = null;
        $read = 0;
        $snapshotted = 0;

        do {
            $batch = (clone $query)->orderBy($key)->limit($batchSize);
            if (null !== $last) {
                $batch->where($key, '>', $last);
            }

            /** @var list<Model> $models */
            $models = $batch->get()->all();
            $batchRead = \count($models);
            if (0 === $batchRead) {
                break;
            }

            // the stored value, not the cast one
            $last = $models[$batchRead - 1]->getAttributes()[$keyName];

            $transactionId = (string) new Ulid();
            $batchSnapshotted = $dryRun
                ? $this->processor->snapshot($models, $transactionId, $force, true)
                : $storage->transaction(fn (): int => $this->write($entity, $storage, $models, $transactionId, $force, $batchSize));

            $read += $batchRead;
            $snapshotted += $batchSnapshotted;
            if (null !== $onBatch) {
                $onBatch($batchRead, $batchSnapshotted);
            }
        } while ($batchRead === $batchSize);

        return new SnapshotResult($read, $snapshotted);
    }

    /**
     * Writes the snapshot entries of a batch with multi-row INSERT statements, whatever the "batch_size" option.
     *
     * @param list<Model>  $models
     * @param positive-int $batchSize
     */
    private function write(string $entity, Connection $storage, array $models, string $transactionId, bool $force, int $batchSize): int
    {
        // a chained audit table: its head is locked before the batch is read (on SQLite, a transaction that reads
        // before it writes fails when another one writes meanwhile), saved once the batch is linked (created first:
        // it reads the configuration, which may throw)
        $chainHeads = $this->provider->createChainHeads();
        $buffer = new AuditInsertBuffer($batchSize, $this->provider->prepareRowInsert(...));
        $previous = $this->provider->useInsertBuffer($buffer);
        $previousChainHeads = $this->provider->useChainHeads($chainHeads);

        try {
            $auditTable = $chainHeads instanceof ChainHeads ? $this->provider->chainedAuditTable($entity, $storage) : null;
            if (null !== $auditTable) {
                \assert($chainHeads instanceof ChainHeads);
                $chainHeads->lock($storage, [$auditTable]);
            }

            $count = $this->processor->snapshot($models, $transactionId, $force);
            $chainHeads?->save();
        } finally {
            $this->provider->useInsertBuffer($previous);
            $this->provider->useChainHeads($previousChainHeads);
        }

        $buffer->flush();

        return $count;
    }

    /**
     * @return Builder<Model>
     *
     * @throws InvalidArgumentException when $entity is not an audited model
     */
    private function query(string $entity): Builder
    {
        if (!is_a($entity, Model::class, true)) {
            throw new InvalidArgumentException(\sprintf('"%s" is not an Eloquent model.', $entity));
        }

        // an audited model has an audit table: "skip_disabled_entities" only skips the disabled ones
        if (!$this->provider->isAudited($entity)) {
            throw new InvalidArgumentException(\sprintf('Model "%s" is not audited (unknown model or auditing disabled).', $entity));
        }

        return new $entity()->newQueryWithoutScopes();
    }
}
