<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Eloquent\Tests\Persistence\Helper;

use DH\Auditor\Provider\Eloquent\Persistence\Helper\EloquentHelper;
use DH\Auditor\Provider\Eloquent\Tests\Fixtures\Model\Author;
use DH\Auditor\Provider\Eloquent\Tests\Fixtures\Model\Post;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[Small]
final class EloquentHelperTest extends TestCase
{
    public function testGetTableNameFromModelClass(): void
    {
        $this->assertSame('authors', EloquentHelper::getTableName(Author::class));
        $this->assertSame('posts', EloquentHelper::getTableName(Post::class));
    }

    public function testGetRealClassNameStripsProxy(): void
    {
        $this->assertSame(Author::class, EloquentHelper::getRealClassName(Author::class));
    }
}
