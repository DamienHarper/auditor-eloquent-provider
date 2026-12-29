<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Eloquent\Tests\Fixtures\Model\Diagnostic;

use DH\Auditor\Provider\Eloquent\Tests\Fixtures\Model\Comment;
use DH\Auditor\Provider\Eloquent\Tests\Fixtures\Model\PostTagPivot;
use DH\Auditor\Provider\Eloquent\Tests\Fixtures\Model\Tag;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphToMany;

/**
 * A model whose many-to-many relations are, or are not, audited.
 */
class TaggedPost extends Model
{
    public $timestamps = false;

    protected $table = 'posts';

    public function tags(): BelongsToMany
    {
        return $this->belongsToMany(Tag::class, 'post_tag', 'post_id')->using(PostTagPivot::class);
    }

    public function silentTags(): BelongsToMany
    {
        return $this->belongsToMany(Tag::class, 'post_tag', 'post_id');
    }

    public function almostTags(): BelongsToMany
    {
        return $this->belongsToMany(Tag::class, 'post_tag', 'post_id')->using(NotAPivot::class);
    }

    public function silentLabels(): MorphToMany
    {
        return $this->morphToMany(Tag::class, 'taggable');
    }

    /**
     * Without a return type, a relation is not known.
     */
    public function untypedTags()
    {
        return $this->belongsToMany(Tag::class, 'post_tag', 'post_id');
    }

    public function tagsNamed(string $name): BelongsToMany
    {
        return $this->silentTags()->where('title', $name);
    }

    /**
     * Fails on a model that is not saved.
     */
    public function brokenTags(): BelongsToMany
    {
        throw new \LogicException('Not on a new model.');
    }

    public static function allTags(): BelongsToMany
    {
        throw new \LogicException('Not a relation of the model.');
    }

    public function comments(): HasMany
    {
        return $this->hasMany(Comment::class, 'post_id');
    }
}
