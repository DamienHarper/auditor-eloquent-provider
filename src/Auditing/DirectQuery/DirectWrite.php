<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Eloquent\Auditing\DirectQuery;

use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Model;

/**
 * An INSERT, UPDATE, DELETE, TRUNCATE or MERGE statement run without model event on the table of audited models.
 *
 * @internal
 */
final readonly class DirectWrite
{
    /**
     * @param string                $sql         the statement, as run
     * @param Connection            $connection  the connection running it
     * @param string                $table       the audited table it writes to (lowercase, without quotes, with the
     *                                           prefix of the connection)
     * @param non-empty-list<Model> $models      an instance of each audited model stored in the table; the rows are
     *                                           those of the first one
     * @param bool                  $isAudit     whether its changes are to be audited, or only reported
     * @param null|string           $unsupported why its changes cannot be audited, null when they can
     * @param bool                  $isSelect    whether select() runs it, to read the rows of its RETURNING clause
     */
    public function __construct(
        public SqlStatement $statement,
        public string $sql,
        public Connection $connection,
        public string $table,
        public array $models,
        public bool $isAudit = false,
        public ?string $unsupported = null,
        public bool $isSelect = false,
    ) {}

    /**
     * The same statement, prepared on the read server of the connection: its rows are read and its entries written on
     * the write one, out of its transaction.
     */
    public function onReadServer(): self
    {
        return new self(
            $this->statement,
            $this->sql,
            $this->connection,
            $this->table,
            $this->models,
            $this->isAudit,
            $this->isAudit ? $this->unsupported ?? 'it runs on the read server of the connection: run it in a transaction' : null,
        );
    }

    /**
     * Classes of the audited models stored in the table.
     *
     * @return list<class-string<Model>>
     */
    public function entities(): array
    {
        return \array_map(static fn (Model $model): string => $model::class, $this->models);
    }
}
