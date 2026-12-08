<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Eloquent\Tests\Fixtures\Model;

use DH\Auditor\Attribute\Auditable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

#[Auditable]
class Preference extends Model
{
    use SoftDeletes;

    public $timestamps = false;

    protected $table = 'preferences';

    protected $fillable = ['options'];

    protected $casts = ['options' => 'array', 'deleted_at' => 'datetime'];
}
