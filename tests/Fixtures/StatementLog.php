<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Eloquent\Tests\Fixtures;

/**
 * Counts the statements prepared and executed on a PDO connection, by verb and table.
 *
 * Installed with PDO::ATTR_STATEMENT_CLASS (see LoggedStatement), so it sees the statements of Laravel and the raw
 * PDO statements of the provider alike, on every driver.
 */
final class StatementLog
{
    private const string PATTERN = '/^\s*(SELECT\b.*?\bFROM|INSERT\s+INTO|UPDATE|DELETE\s+FROM)\s+[`"]?(\w+)/is';

    /**
     * @var array<string, array{prepared: int, executed: int}>
     */
    private array $statements = [];

    public static function attach(\PDO $pdo): self
    {
        $log = new self();
        $pdo->setAttribute(\PDO::ATTR_STATEMENT_CLASS, [LoggedStatement::class, [$log]]);

        return $log;
    }

    public static function detach(\PDO $pdo): void
    {
        $pdo->setAttribute(\PDO::ATTR_STATEMENT_CLASS, [\PDOStatement::class]);
    }

    public function prepared(string $sql): void
    {
        ++$this->entry($sql)['prepared'];
    }

    public function executed(string $sql): void
    {
        ++$this->entry($sql)['executed'];
    }

    public function clear(): void
    {
        $this->statements = [];
    }

    /**
     * Statements by key ("INSERT posts_audit", "SELECT tags"…), sorted by key.
     *
     * @param null|\Closure(string $verb, string $table): bool $filter keeps the keys it accepts
     *
     * @return array<string, array{prepared: int, executed: int}>
     */
    public function counts(?\Closure $filter = null): array
    {
        $counts = [];
        foreach ($this->statements as $key => $count) {
            [$verb, $table] = explode(' ', $key, 2);
            if (!$filter instanceof \Closure || $filter($verb, $table)) {
                $counts[$key] = $count;
            }
        }

        ksort($counts);

        return $counts;
    }

    /**
     * @return array{prepared: int, executed: int}
     */
    private function &entry(string $sql): array
    {
        $key = 1 === preg_match(self::PATTERN, $sql, $matches)
            ? mb_strtoupper(strtok($matches[1], " \t\n")).' '.mb_strtolower($matches[2])
            : 'OTHER '.mb_strtoupper((string) strtok(mb_ltrim($sql), " \t\n"));

        $this->statements[$key] ??= ['prepared' => 0, 'executed' => 0];

        return $this->statements[$key];
    }
}
