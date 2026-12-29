<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Eloquent\Tests\Fixtures\Revert;

use Illuminate\Database\Eloquent\Casts\AsStringable;

/**
 * Its key is an object.
 */
class CastLabel extends Label
{
    protected $casts = ['id' => AsStringable::class];
}
