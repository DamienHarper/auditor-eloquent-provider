<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Eloquent\Tests\Fixtures\Model;

use Illuminate\Database\Eloquent\Relations\Pivot;

/**
 * Pivot of Post::featuredComments(), a second many-to-many relation of Post, towards a model without __toString().
 */
class PostCommentPivot extends Pivot
{
    public $incrementing = false;

    public $timestamps = false;

    protected $table = 'post_comment';
}
