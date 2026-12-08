<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Eloquent\Tests\Fixtures\Model;

use DH\Auditor\Attribute\DiffLabel;

/**
 * Replaces, with a class-level attribute, the property-level #[DiffLabel] it inherits from RelabelledProduct.
 */
#[DiffLabel(resolver: 'App\Resolver\ChildLabelResolver', field: 'category_id')]
class ClassRelabelledProduct extends RelabelledProduct {}
