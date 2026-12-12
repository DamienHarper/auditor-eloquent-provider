<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Eloquent\Tests\Fixtures\Model;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;

class Post extends Model implements \Stringable
{
    use SoftDeletes;

    public $timestamps = false;

    protected $table = 'posts';

    protected $fillable = ['title', 'body', 'created_at', 'author_id'];

    protected $casts = ['created_at' => 'datetime', 'deleted_at' => 'datetime'];

    public function __toString(): string
    {
        return (string) ($this->title ?? self::class.'#'.$this->getKey());
    }

    public function author(): BelongsTo
    {
        return $this->belongsTo(Author::class);
    }

    public function latestComment(): HasOne
    {
        return $this->hasOne(Comment::class)->latestOfMany();
    }

    public function comments(): HasMany
    {
        return $this->hasMany(Comment::class);
    }

    public function tags(): BelongsToMany
    {
        return $this->belongsToMany(Tag::class, 'post_tag')->using(PostTagPivot::class);
    }

    /**
     * Table post_comment: only created by the tests that use it.
     */
    public function featuredComments(): BelongsToMany
    {
        return $this->belongsToMany(Comment::class, 'post_comment')->using(PostCommentPivot::class);
    }

    /**
     * Table post_tag_title (only created by the tests that use it): the pivot points to the title of the tag.
     */
    public function tagsByTitle(): BelongsToMany
    {
        return $this->belongsToMany(Tag::class, 'post_tag_title', 'post_id', 'tag_title', 'id', 'title')->using(PostTagTitlePivot::class);
    }
}
