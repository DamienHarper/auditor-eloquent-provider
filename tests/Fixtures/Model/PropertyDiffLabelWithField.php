<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Eloquent\Tests\Fixtures\Model;

use DH\Auditor\Attribute\Auditable;
use DH\Auditor\Attribute\DiffLabel;
use DH\Auditor\Provider\Eloquent\Tests\Fixtures\Resolver\CategoryLabelResolver;
use Illuminate\Database\Eloquent\Model;

#[Auditable]
class PropertyDiffLabelWithField extends Model
{
    #[DiffLabel(resolver: CategoryLabelResolver::class, field: 'category_id')]
    protected mixed $category = null;
}
