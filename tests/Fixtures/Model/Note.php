<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Eloquent\Tests\Fixtures\Model;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * A note on a post or an author (morphTo), which also names a post by its title (belongsTo with another owner key).
 */
class Note extends Model
{
    public $timestamps = false;

    protected $table = 'notes';

    protected $fillable = ['body', 'notable_type', 'notable_id', 'post_title'];

    public function notable(): MorphTo
    {
        return $this->morphTo();
    }

    public function titledPost(): BelongsTo
    {
        return $this->belongsTo(Post::class, 'post_title', 'title');
    }
}
