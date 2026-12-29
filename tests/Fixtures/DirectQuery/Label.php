<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Eloquent\Tests\Fixtures\DirectQuery;

use Illuminate\Database\Eloquent\Model;

/**
 * Its key is given by the application.
 */
class Label extends Model
{
    public $incrementing = false;

    public $timestamps = false;

    protected $table = 'labels';

    protected $primaryKey = 'code';

    protected $keyType = 'string';
}
