<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Eloquent\Auditing\Snapshot;

/**
 * Outcome of Snapshotter::snapshot().
 */
final readonly class SnapshotResult
{
    /**
     * @param int $read        models read
     * @param int $snapshotted models snapshotted (or that would be, in a dry run)
     */
    public function __construct(
        public int $read,
        public int $snapshotted,
    ) {}

    /**
     * Models left out: they already have an audit history.
     */
    public function skipped(): int
    {
        return $this->read - $this->snapshotted;
    }
}
