<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Eloquent\Tests\Fixtures\DirectQuery;

use DH\Auditor\Provider\Eloquent\Tests\Fixtures\Model\Tag;

/**
 * Shares the table of Tag, and names a key that several rows can have.
 */
class TitledTag extends Tag
{
    public $incrementing = false;

    protected $primaryKey = 'title';

    protected $keyType = 'string';
}
