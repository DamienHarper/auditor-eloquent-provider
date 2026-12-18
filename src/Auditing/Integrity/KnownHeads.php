<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Eloquent\Auditing\Integrity;

/**
 * Chain heads known to exist, by PDO connection: ChainHeads checks that a head exists before it locks it once per
 * provider, not once per transaction.
 *
 * @internal
 */
final class KnownHeads
{
    /**
     * @var \WeakMap<\PDO, array<string, true>>
     */
    private \WeakMap $heads;

    public function __construct()
    {
        $this->heads = new \WeakMap();
    }

    public function has(\PDO $pdo, string $auditTable): bool
    {
        return isset($this->heads[$pdo][mb_strtolower($auditTable)]);
    }

    /**
     * @param iterable<string> $auditTables
     */
    public function add(\PDO $pdo, iterable $auditTables): void
    {
        $heads = $this->heads[$pdo] ?? [];
        foreach ($auditTables as $auditTable) {
            $heads[mb_strtolower($auditTable)] = true;
        }

        $this->heads[$pdo] = $heads;
    }

    /**
     * @param iterable<string> $auditTables
     */
    public function forget(\PDO $pdo, iterable $auditTables): void
    {
        $heads = $this->heads[$pdo] ?? [];
        foreach ($auditTables as $auditTable) {
            unset($heads[mb_strtolower($auditTable)]);
        }

        $this->heads[$pdo] = $heads;
    }

    public function clear(): void
    {
        $this->heads = new \WeakMap();
    }
}
