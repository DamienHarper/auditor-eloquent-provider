<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Eloquent\Tests\Fixtures\Model;

use DH\Auditor\Attribute\Auditable;
use Illuminate\Database\Eloquent\Model;

#[Auditable(enabled: false)]
class DisabledModel extends Model
{
    public $timestamps = false;

    protected $table = 'disabled_models';
}
