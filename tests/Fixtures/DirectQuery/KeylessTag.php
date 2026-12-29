<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Eloquent\Tests\Fixtures\DirectQuery;

use DH\Auditor\Provider\Eloquent\Tests\Fixtures\Model\Tag;

/**
 * Shares the table of Tag, and does not tell its key.
 */
class KeylessTag extends Tag
{
    public $incrementing = false;
    protected $primaryKey = '';
}
