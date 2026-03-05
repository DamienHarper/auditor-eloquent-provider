<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Eloquent\Persistence\Reader\Filter;

interface FilterInterface
{
    public function getName(): string;

    /**
     * Returns an array with 'sql' (raw SQL fragment) and 'params' (named bindings).
     *
     * @return array{sql: string, params: array<string, mixed>}
     */
    public function getSQL(): array;
}
