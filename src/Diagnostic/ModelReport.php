<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Eloquent\Diagnostic;

use DH\Auditor\Provider\Eloquent\Auditing\NotAuditedReason;

/**
 * What is audited of one model.
 */
final readonly class ModelReport
{
    /**
     * @param ?string                          $auditTable null when the model has none
     * @param ?string                          $lastEntry  date of the last entry of the audit table, as stored; null without entry
     * @param array<string, ?NotAuditedReason> $fields     why each column of the table is not audited (null when it is), by name
     * @param array<string, bool>              $relations  whether the many-to-many relations found record their changes, by name
     */
    public function __construct(
        public string $model,
        public ?NotAuditedReason $reason,
        public ?string $auditTable,
        public ?string $lastEntry,
        public array $fields,
        public array $relations,
    ) {}
}
