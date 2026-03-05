<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Eloquent\Model;

/**
 * Lightweight value object representing the target side of a M2M pivot operation.
 * Holds the related entity ID when no Model instance is available.
 */
final readonly class PivotTarget
{
    public function __construct(public mixed $id) {}
}
