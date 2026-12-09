<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Eloquent\Tests\Fixtures\Model;

use Illuminate\Database\Eloquent\Casts\Attribute;

/**
 * An author whose key reads differently from the stored value.
 */
final class PrefixedKeyAuthor extends Author
{
    /**
     * @return Attribute<string, never>
     */
    protected function id(): Attribute
    {
        return Attribute::get(static fn (mixed $value): string => 'A-'.(\is_scalar($value) ? (string) $value : ''));
    }
}
