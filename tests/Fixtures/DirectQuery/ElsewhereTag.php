<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Eloquent\Tests\Fixtures\DirectQuery;

use Illuminate\Database\Eloquent\Model;

/**
 * A table named "tags" too, on another connection.
 */
class ElsewhereTag extends Model
{
    public $timestamps = false;

    protected $connection = 'elsewhere';

    protected $table = 'tags';
}
