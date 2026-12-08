<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Eloquent\Tests\Fixtures\Resolver;

use DH\Auditor\Contract\DiffLabelResolverInterface;

final class CategoryLabelResolver implements DiffLabelResolverInterface
{
    private const array LABELS = [1 => 'Books', 2 => 'Electronics'];

    public function __invoke(mixed $value): ?string
    {
        return self::LABELS[(int) $value] ?? null;
    }
}
