<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Eloquent\Tests\Fixtures\DirectQuery;

use DH\Auditor\Provider\Eloquent\Tests\Fixtures\Model\Tag;

/**
 * Shares the table of Tag, and names a key its table does not have.
 */
class MiskeyedTag extends Tag
{
    public $incrementing = false;

    protected $primaryKey = 'nope';

    protected $keyType = 'string';
}
