<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Eloquent\Tests\Fixtures\DirectQuery;

use DH\Auditor\Provider\Eloquent\Tests\Fixtures\Model\Tag;

/**
 * Shares the table of Tag, and gives the rows of even keys as AuditedTag (single table inheritance).
 */
class PolymorphicTag extends Tag
{
    // no type in PHPDoc: php-cs-fixer would write them, and the parent has none
    public function newFromBuilder($attributes = [], $connection = null): Tag
    {
        return 0 === (int) $attributes['id'] % 2 ? new AuditedTag()->newFromBuilder($attributes, $connection) : parent::newFromBuilder($attributes, $connection);
    }
}
