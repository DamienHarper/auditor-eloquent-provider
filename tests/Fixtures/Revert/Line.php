<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Eloquent\Tests\Fixtures\Revert;

use Illuminate\Database\Eloquent\Model;

/**
 * Its total is computed by the database.
 */
class Line extends Model
{
    public $timestamps = false;

    protected $table = 'lines';

    protected $guarded = [];

    protected $attributes = ['currency' => 'EUR', 'unit' => 'h', 'version' => null];

    protected $casts = ['options' => 'object', 'extra' => 'array'];
}
