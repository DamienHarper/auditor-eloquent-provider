<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Eloquent\Tests\Fixtures\Model;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Author extends Model implements \Stringable
{
    public $timestamps = false;

    protected $table = 'authors';

    protected $fillable = ['fullname', 'email'];

    public function __toString(): string
    {
        return (string) ($this->fullname ?? self::class.'#'.$this->getKey());
    }

    public function posts(): HasMany
    {
        return $this->hasMany(Post::class);
    }
}
