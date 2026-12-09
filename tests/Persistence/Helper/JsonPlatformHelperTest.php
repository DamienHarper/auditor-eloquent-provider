<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Eloquent\Tests\Persistence\Helper;

use DH\Auditor\Exception\InvalidArgumentException;
use DH\Auditor\Provider\Eloquent\Persistence\Helper\JsonPlatformHelper;
use DH\Auditor\Provider\Eloquent\Tests\Traits\Schema\DefaultSchemaSetupTrait;
use Illuminate\Database\Connection;
use Illuminate\Database\MySqlConnection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[Small]
final class JsonPlatformHelperTest extends TestCase
{
    use DefaultSchemaSetupTrait;

    public function testTheDatabasesOfTheTestsSupportJsonSearch(): void
    {
        $this->assertTrue(JsonPlatformHelper::isJsonSearchSupported($this->getDefaultConnection()));
    }

    #[DataProvider('provideVersionsCases')]
    public function testVersions(string $driver, bool $maria, string $version, bool $supported, string $name): void
    {
        $connection = $this->connection($driver, $maria, $version);

        $this->assertSame($supported, JsonPlatformHelper::isJsonSearchSupported($connection));
        $this->assertSame($name, JsonPlatformHelper::getPlatformName($connection));
    }

    /**
     * @return iterable<string, array{string, bool, string, bool, string}>
     */
    public static function provideVersionsCases(): iterable
    {
        yield 'MySQL 5.6' => ['mysql', false, '5.6.51', false, 'MySQL'];

        yield 'MySQL 5.7' => ['mysql', false, '5.7.44-log', true, 'MySQL'];

        yield 'MySQL 8.4' => ['mysql', false, '8.4.3', true, 'MySQL'];

        yield 'MariaDB 10.2.2 behind the MySQL prefix' => ['mysql', true, '5.5.5-10.2.2-MariaDB', false, 'MariaDB'];

        yield 'MariaDB 10.2.3 behind the MySQL prefix' => ['mysql', true, '5.5.5-10.2.3-MariaDB-log', true, 'MariaDB'];

        yield 'MariaDB 11.8' => ['mariadb', true, '11.8.2-MariaDB-ubu2404', true, 'MariaDB'];

        yield 'PostgreSQL 9.3' => ['pgsql', false, '9.3.25', false, 'PostgreSQL'];

        yield 'PostgreSQL 17' => ['pgsql', false, '17.2 (Debian 17.2-1.pgdg120+1)', true, 'PostgreSQL'];

        yield 'SQLite 3.37' => ['sqlite', false, '3.37.2', false, 'SQLite'];

        yield 'SQLite 3.45' => ['sqlite', false, '3.45.1', true, 'SQLite'];

        yield 'SQL Server' => ['sqlsrv', false, '16.00.1000', false, 'sqlsrv'];
    }

    public function testAnUnreadableVersionIsAssumedSupported(): void
    {
        $connection = $this->createStub(Connection::class);
        $connection->method('getDriverName')->willReturn('pgsql');
        $connection->method('getServerVersion')->willThrowException(new \RuntimeException('No version.'));

        $this->assertTrue(JsonPlatformHelper::isJsonSearchSupported($connection));

        $connection = $this->connection('pgsql', false, 'unknown');
        $this->assertTrue(JsonPlatformHelper::isJsonSearchSupported($connection));
    }

    public function testJsonPlatform(): void
    {
        $this->assertSame(JsonPlatformHelper::POSTGRESQL, JsonPlatformHelper::jsonPlatform($this->connection('pgsql', false, '15.4'), 'Feature'));
        $this->assertSame(JsonPlatformHelper::MARIADB, JsonPlatformHelper::jsonPlatform($this->connection('mysql', true, '11.4.2-MariaDB'), 'Feature'));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Feature requires native JSON support, which this SQLite version lacks.');

        JsonPlatformHelper::jsonPlatform($this->connection('sqlite', false, '3.31.1'), 'Feature');
    }

    private function connection(string $driver, bool $maria, string $version): Connection
    {
        $connection = \in_array($driver, ['mysql', 'mariadb'], true) ? $this->createStub(MySqlConnection::class) : $this->createStub(Connection::class);
        $connection->method('getDriverName')->willReturn($driver);
        $connection->method('getServerVersion')->willReturn($version);
        if ($connection instanceof MySqlConnection) {
            $connection->method('isMaria')->willReturn($maria);
        }

        return $connection;
    }
}
