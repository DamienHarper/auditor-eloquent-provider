<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Eloquent\Diagnostic;

/**
 * What the Doctor has to say about a check.
 */
final readonly class Finding
{
    /**
     * @param ?string $advice what to do about it
     * @param ?string $entity the only model the finding is about, null when it is about more than one
     */
    public function __construct(
        public Severity $severity,
        public string $message,
        public ?string $advice = null,
        public ?string $entity = null,
    ) {}
}
