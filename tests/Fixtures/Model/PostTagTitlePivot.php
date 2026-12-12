<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Eloquent\Tests\Fixtures\Model;

use Illuminate\Database\Eloquent\Relations\Pivot;

/**
 * Pivot of Post::tagsByTitle(), a many-to-many relation whose related key is not the primary key of the related model.
 */
class PostTagTitlePivot extends Pivot
{
    public $incrementing = false;

    public $timestamps = false;

    protected $table = 'post_tag_title';
}
