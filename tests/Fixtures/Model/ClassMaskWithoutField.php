<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Eloquent\Tests\Fixtures\Model;

use DH\Auditor\Attribute\Auditable;
use DH\Auditor\Attribute\Mask;
use Illuminate\Database\Eloquent\Model;

#[Auditable]
#[Mask]
class ClassMaskWithoutField extends Model {}
