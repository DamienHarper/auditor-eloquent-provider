<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Eloquent\Tests\Persistence\Reader\Filter;

use DH\Auditor\Exception\InvalidArgumentException;
use DH\Auditor\Provider\Eloquent\Persistence\Reader\Filter\RootFilter;
use DH\Auditor\Provider\Eloquent\Persistence\Reader\Query;
use Illuminate\Database\Connection;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/**
 * The entries read through the filter are covered by RootIndexTest and RootQueryTest, on every platform.
 *
 * @internal
 */
#[Small]
final class RootFilterTest extends TestCase
{
    #[TestWith(['mysql', '8.4.0'])]
    #[TestWith(['mariadb', '11.8.2-MariaDB'])]
    #[TestWith(['pgsql', '17.2'])]
    #[TestWith(['sqlite', '3.15.0'])]
    #[TestWith(['sqlite', '3.46.1'])]
    public function testTheRootIndexIsReadOnceWhereRowValuesAreCompared(string $driver, string $version): void
    {
        $filter = new RootFilter('App\Post', 3);
        $sql = $filter->getSQLForQuery($this->query($driver, $version));

        $this->assertMatchesRegularExpression('/^\(posts_audit\.object_id, posts_audit\.transaction_id\) IN \(SELECT r\.object_id, r\.transaction_id FROM audit_root r WHERE r\.root_class = :root_\w+_class AND r\.root_id = :root_\w+_id AND r\.audit_table = :root_\w+_table\)$/', $sql['sql']);
        $this->assertSame(['App\Post', '3', 'posts_audit'], array_values($sql['params']));
    }

    #[TestWith(['sqlite', '3.14.2'])]
    #[TestWith(['sqlsrv', '16.0'])]
    public function testOtherPlatformsCorrelateTheRootIndex(string $driver, string $version): void
    {
        $filter = new RootFilter('App\Post', 3, ['post']);
        $sql = $filter->getSQLForQuery($this->query($driver, $version));

        $this->assertMatchesRegularExpression('/^EXISTS \(SELECT 1 FROM audit_root r WHERE r\.root_class = :root_\w+_class AND r\.root_id = :root_\w+_id AND r\.audit_table = :root_\w+_table AND r\.root_path IN \(:root_\w+_paths\) AND r\.object_id = posts_audit\.object_id AND r\.transaction_id = posts_audit\.transaction_id\)$/', $sql['sql']);
        $this->assertSame(['App\Post', '3', 'posts_audit', ['post']], array_values($sql['params']));
    }

    public function testThePathOfAnEntryIsAlwaysCorrelated(): void
    {
        $sql = new RootFilter('App\Post', 3)->getRootPathSQL($this->query('mysql', '8.4.0'));

        $this->assertMatchesRegularExpression('/^\(SELECT MIN\(r\.root_path\) FROM audit_root r WHERE .* AND r\.object_id = posts_audit\.object_id AND r\.transaction_id = posts_audit\.transaction_id\)$/', $sql['sql']);
    }

    public function testTheFilterNeedsItsQuery(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new RootFilter('App\Post', 3)->getSQL();
    }

    private function query(string $driver, string $version): Query
    {
        $connection = $this->createStub(Connection::class);
        $connection->method('getDriverName')->willReturn($driver);
        $connection->method('getServerVersion')->willReturn($version);

        return new Query('posts_audit', $connection, 'UTC')->setRootIndexTable('audit_root');
    }
}
