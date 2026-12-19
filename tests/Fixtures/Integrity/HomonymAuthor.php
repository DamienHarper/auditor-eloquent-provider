<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Eloquent\Tests\Fixtures\Integrity;

use Illuminate\Database\Eloquent\Model;

/**
 * A model of the second connection of MultipleStoragesTest.
 */
class HomonymAuthor extends Model
{
    public $timestamps = false;

    protected $connection = 'second';

    protected $table = 'authors';

    protected $fillable = ['name'];
}
