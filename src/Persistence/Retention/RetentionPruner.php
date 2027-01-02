<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Eloquent\Persistence\Retention;

use DH\Auditor\Exception\CheckpointDispatchException;
use DH\Auditor\Exception\InvalidArgumentException;
use DH\Auditor\Model\RetentionPolicy;
use DH\Auditor\Provider\Eloquent\Configuration;
use DH\Auditor\Provider\Eloquent\EloquentProvider;
use DH\Auditor\Provider\Eloquent\Persistence\Integrity\IntegrityManager;
use DH\Auditor\Provider\Eloquent\Persistence\Schema\SchemaManager;
use DH\Auditor\Provider\Eloquent\Tests\Persistence\Retention\RetentionPrunerTest;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;

/**
 * Deletes audit entries according to per-model retention policies.
 *
 * For a given model, an audit entry is deleted when:
 * - it was created before the cutoff: the model's own "max_age" when set, the default cutoff otherwise (no default
 *   cutoff and no "max_age" means no age-based deletion);
 * - or it is not among the "max_entries" most recent entries of the model (when set).
 *
 * The audit table of a model holds the entries of every model class that shares its database table: the policy of
 * one of them applies to all their entries.
 *
 * Rows of the audit root index that no longer match an entry of the table are deleted along with the entries.
 *
 * @see RetentionPrunerTest
 */
final readonly class RetentionPruner
{
    public const string DATE_FORMAT = 'Y-m-d H:i:s';

    public function __construct(private EloquentProvider $provider) {}

    /**
     * Returns "now" in the timezone audit entries are written in.
     */
    public function now(): \DateTimeImmutable
    {
        return new \DateTimeImmutable('now', $this->getTimezone());
    }

    public function getTimezone(): \DateTimeZone
    {
        return new \DateTimeZone($this->provider->getAuditor()->getConfiguration()->timezone);
    }

    /**
     * Returns every model class that has an audit table.
     *
     * @return list<string>
     */
    public function getAuditableEntities(): array
    {
        return array_values(array_filter(
            \array_map(\strval(...), array_keys($this->configuration()->getEntities())),
            $this->provider->hasAuditTable(...),
        ));
    }

    /**
     * Returns the non-empty retention policies of the given models, keyed by model class.
     *
     * Every model is checked before returning, so that an invalid configuration is reported as a whole and fails
     * before any deletion.
     *
     * @param iterable<string> $entities
     *
     * @return array<string, RetentionPolicy>
     *
     * @throws InvalidArgumentException listing every invalid policy
     */
    public function getPolicies(iterable $entities): array
    {
        $options = $this->configuration()->getEntities();

        $policies = [];
        $errors = [];
        foreach ($entities as $entity) {
            $entityOptions = $options[$entity] ?? [];
            $maxAge = $entityOptions['max_age'] ?? null;
            $maxEntries = $entityOptions['max_entries'] ?? null;

            if (null !== $maxAge && !\is_string($maxAge)) {
                $errors[] = \sprintf('Model "%s": "max_age" must be a string, %s given.', $entity, get_debug_type($maxAge));

                continue;
            }

            if (null !== $maxEntries && !\is_int($maxEntries)) {
                $errors[] = \sprintf('Model "%s": "max_entries" must be an integer, %s given.', $entity, get_debug_type($maxEntries));

                continue;
            }

            try {
                $policy = new RetentionPolicy($maxAge, $maxEntries);
            } catch (InvalidArgumentException $exception) {
                $errors[] = \sprintf('Model "%s": %s', $entity, $exception->getMessage());

                continue;
            }

            if (!$policy->isEmpty()) {
                $policies[$entity] = $policy;
            }
        }

        if ([] !== $errors) {
            throw new InvalidArgumentException(implode("\n", $errors));
        }

        return $policies;
    }

    /**
     * Deletes the audit entries of a model selected by its retention rules (see class description).
     *
     * @param null|\DateTimeImmutable $defaultCutoff cutoff applied when the model has no "max_age"; null leaves its entries untouched
     * @param bool                    $dryRun        when true, statements are computed but not executed
     *
     * @return list<string> the DELETE statements, parameters inlined, for display purposes
     *
     * @throws InvalidArgumentException    when the model has no audit table
     * @throws CheckpointDispatchException when the prune checkpoint of a chained table is stored but a listener of
     *                                     CheckpointCreatedEvent failed: the entries are deleted all the same, the
     *                                     statements run are in the exception
     */
    public function pruneEntity(string $entity, ?RetentionPolicy $policy, ?\DateTimeImmutable $defaultCutoff, bool $dryRun = false): array
    {
        if (!$this->provider->hasAuditTable($entity)) {
            throw new InvalidArgumentException(\sprintf('Model "%s" has no audit table.', $entity));
        }

        $connection = $this->provider->getStorageServiceForEntity($entity)->getConnection();
        $auditTable = new SchemaManager($this->provider)->getAuditTableName($entity);

        $statements = [];

        // Age-based deletion
        $cutoff = $policy?->getCutoff($this->now()) ?? $defaultCutoff;
        $failure = null;
        if ($this->configuration()->isChainedAuditTable($auditTable)) {
            try {
                $statements = $this->pruneChain($connection, $auditTable, $cutoff, $policy?->maxEntries, $dryRun);
            } catch (CheckpointDispatchException $checkpointDispatchException) {
                // the entries are deleted and the checkpoint stored, only its publication failed: the index is pruned too
                $failure = $checkpointDispatchException;
                $statements = $checkpointDispatchException->statements;
            }
        } elseif ($cutoff instanceof \DateTimeImmutable) {
            $statements[] = $this->delete(
                $connection->table($auditTable)->where('created_at', '<', $cutoff->setTimezone($this->getTimezone())->format(self::DATE_FORMAT)),
                $dryRun,
            );
        }

        // Count-based deletion: keep the "max_entries" most recent entries (most recent first, ties broken by id)
        if (null !== $policy?->maxEntries && !$this->configuration()->isChainedAuditTable($auditTable)) {
            // the most recent entry beyond the "max_entries" kept ones; none means nothing to delete
            $boundary = $connection->table($auditTable)
                ->select(['created_at', 'id'])
                ->orderByDesc('created_at')
                ->orderByDesc('id')
                ->offset($policy->maxEntries)
                ->limit(1)
                ->first()
            ;
            if (null !== $boundary) {
                // a stdClass row (typed "object" by Illuminate 11)
                $row = (array) $boundary;
                \assert(\is_string($row['created_at']) && is_numeric($row['id']));
                $createdAt = $row['created_at'];
                $id = (int) $row['id'];

                $statements[] = $this->delete(
                    $connection->table($auditTable)->where(static function (Builder $query) use ($createdAt, $id): void {
                        $query->where('created_at', '<', $createdAt)
                            ->orWhere(static fn (Builder $query): Builder => $query->where('created_at', '=', $createdAt)->where('id', '<=', $id))
                        ;
                    }),
                    $dryRun,
                );
            }
        }

        $configuration = $this->configuration();
        $indexTable = $configuration->getRootIndexTableName();
        if ([] !== $statements && $configuration->hasRoots() && $connection->getSchemaBuilder()->hasTable($indexTable)) {
            // the index rows of the table whose entry is gone
            $statements[] = $this->delete(
                $connection->table($indexTable)
                    ->where('audit_table', '=', $auditTable)
                    ->whereNotExists(static fn (Builder $query): Builder => $query->selectRaw('1')
                        ->from($auditTable)
                        ->whereColumn($auditTable.'.object_id', '=', $indexTable.'.object_id')
                        ->whereColumn($auditTable.'.transaction_id', '=', $indexTable.'.transaction_id')),
                $dryRun,
            );
        }

        if ($failure instanceof CheckpointDispatchException) {
            throw $failure->withStatements($statements);
        }

        return $statements;
    }

    /**
     * Prunes a chained audit table: only its start, up to the first entry the policy keeps, so that the chain stays
     * whole (an entry it selects after one it keeps stays until a later run can reach it). The deletion is recorded
     * with a prune checkpoint.
     *
     * @return list<string>
     */
    private function pruneChain(Connection $connection, string $auditTable, ?\DateTimeImmutable $cutoff, ?int $maxEntries, bool $dryRun): array
    {
        $boundary = null;
        if (null !== $maxEntries) {
            $boundary = $connection->table($auditTable)
                ->select(['created_at', 'id'])
                ->orderByDesc('created_at')
                ->orderByDesc('id')
                ->offset($maxEntries)
                ->limit(1)
                ->first()
            ;
            $boundary = null === $boundary ? null : (array) $boundary;
        }

        if (!$cutoff instanceof \DateTimeImmutable && null === $boundary) {
            return [];
        }

        $timezone = $this->getTimezone();
        $condition = static function (Builder $query) use ($cutoff, $boundary, $timezone): void {
            if ($cutoff instanceof \DateTimeImmutable) {
                $query->orWhere('created_at', '<', $cutoff->setTimezone($timezone)->format(self::DATE_FORMAT));
            }

            if (null !== $boundary) {
                \assert(\is_string($boundary['created_at']) && is_numeric($boundary['id']));
                $createdAt = $boundary['created_at'];
                $id = (int) $boundary['id'];
                $query->orWhere('created_at', '<', $createdAt)
                    ->orWhere(static fn (Builder $query): Builder => $query->where('created_at', '=', $createdAt)->where('id', '<=', $id))
                ;
            }
        };

        [, $statements] = new IntegrityManager($this->provider)->prunePrefix($auditTable, $condition, $dryRun);

        return $statements;
    }

    private function delete(Builder $query, bool $dryRun): string
    {
        $grammar = $query->getGrammar();
        $connection = $query->getConnection();
        \assert($connection instanceof Connection);

        $sql = $grammar->substituteBindingsIntoRawSql(
            $grammar->compileDelete($query),
            $connection->prepareBindings($grammar->prepareBindingsForDelete($query->getRawBindings())),
        );

        if (!$dryRun) {
            $query->delete();
        }

        return $sql;
    }

    private function configuration(): Configuration
    {
        $configuration = $this->provider->getConfiguration();
        \assert($configuration instanceof Configuration);

        return $configuration;
    }
}
