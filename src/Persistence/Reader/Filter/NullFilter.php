<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Eloquent\Persistence\Reader\Filter;

final readonly class NullFilter implements FilterInterface
{
    public function __construct(private string $name) {}

    public function getName(): string
    {
        return $this->name;
    }

    public function getSQL(): array
    {
        return [
            'sql' => \sprintf('%s IS NULL', $this->name),
            'params' => [],
        ];
    }
}
