<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Eloquent\Tests\Fixtures\Integrity;

use Illuminate\Database\Eloquent\Model;

/**
 * A model of the second connection of MultipleStoragesTest.
 */
class Writer extends Model
{
    public $timestamps = false;

    protected $connection = 'second';

    protected $table = 'writers';

    protected $fillable = ['name'];
}
