<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Eloquent\Tests\Fixtures\Model;

use Illuminate\Database\Eloquent\Model;

/**
 * A model with a natural (not incrementing) key.
 */
class Country extends Model
{
    public $incrementing = false;

    public $timestamps = false;

    protected $table = 'countries';

    protected $primaryKey = 'code';

    protected $keyType = 'string';
}
