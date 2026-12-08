<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Eloquent\Tests\Fixtures\Model;

use DH\Auditor\Attribute\DiffLabel;

/**
 * Inherits the #[DiffLabel] of Product, and replaces the one of "category_id" with a property-level attribute.
 */
class RelabelledProduct extends Product
{
    #[DiffLabel(resolver: 'App\Resolver\OtherLabelResolver')]
    protected mixed $category_id = null;
}
