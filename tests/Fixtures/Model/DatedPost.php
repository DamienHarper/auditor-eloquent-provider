<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Eloquent\Tests\Fixtures\Model;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * A post whose dates are maintained by Laravel (the "updated_at" column is only created by the tests that use it).
 */
class DatedPost extends Model
{
    use SoftDeletes;

    protected $table = 'posts';

    protected $guarded = [];
}
