<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Eloquent\Tests\Fixtures\DirectQuery;

use Illuminate\Database\Eloquent\Model;

/**
 * Shares the table of Tag. The table only has an update date in the tests that add it.
 */
class TimestampedTag extends Model
{
    public const CREATED_AT = null;

    protected $table = 'tags';
}
