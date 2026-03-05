<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Eloquent\Tests\Fixtures\Model;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class Tag extends Model implements \Stringable
{
    public $timestamps = false;

    protected $table = 'tags';

    protected $fillable = ['title'];

    public function __toString(): string
    {
        return (string) ($this->title ?? self::class.'#'.$this->getKey());
    }

    public function posts(): BelongsToMany
    {
        return $this->belongsToMany(Post::class, 'post_tag')->using(PostTagPivot::class);
    }
}
