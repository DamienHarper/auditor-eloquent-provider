<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Eloquent\Tests\Fixtures\Model;

use DH\Auditor\Attribute\Auditable;
use DH\Auditor\Attribute\DiffLabel;
use DH\Auditor\Provider\Eloquent\Tests\Fixtures\Resolver\CategoryLabelResolver;
use Illuminate\Database\Eloquent\Model;

#[Auditable]
#[DiffLabel(resolver: CategoryLabelResolver::class)]
class ClassDiffLabelWithoutField extends Model {}
