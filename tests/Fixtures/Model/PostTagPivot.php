<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Eloquent\Tests\Fixtures\Model;

use Illuminate\Database\Eloquent\Relations\Pivot;

/**
 * Custom pivot model so that BelongsToMany fires Eloquent model events on attach/detach.
 * Standard attach()/detach() without ->using() performs raw SQL and does not fire events.
 */
class PostTagPivot extends Pivot
{
    public $incrementing = false;

    public $timestamps = false;

    protected $table = 'post_tag';
}
