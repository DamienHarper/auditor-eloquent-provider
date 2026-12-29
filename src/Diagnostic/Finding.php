<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Eloquent\Diagnostic;

/**
 * What the Doctor has to say about a check.
 */
final readonly class Finding
{
    /**
     * @param ?string      $advice what to do about it
     * @param list<string> $models the models the finding is about, none when it is about the whole setup
     */
    public function __construct(
        public Severity $severity,
        public string $message,
        public ?string $advice = null,
        public array $models = [],
    ) {}

    /**
     * Whether the finding matters to a model: it is about it, or about the whole setup.
     */
    public function concerns(string $model): bool
    {
        return [] === $this->models || \in_array($model, $this->models, true);
    }
}
