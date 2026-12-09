<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Eloquent\Persistence\Helper;

use DH\Auditor\Exception\InvalidArgumentException;
use Illuminate\Database\Connection;
use Illuminate\Database\MySqlConnection;

/**
 * JSON search support of the database of a connection: the filters that read the diffs or the blame JSON columns
 * (ChangedFieldFilter, BlameOriginFilter, ImpersonatorFilter) need native JSON functions.
 */
final class JsonPlatformHelper
{
    public const string MYSQL = 'mysql';

    public const string MARIADB = 'mariadb';

    public const string POSTGRESQL = 'pgsql';

    public const string SQLITE = 'sqlite';

    /**
     * First versions with the JSON functions the filters use.
     */
    private const array MINIMUM_VERSIONS = [
        self::MYSQL => '5.7.0',
        self::MARIADB => '10.2.3',
        self::POSTGRESQL => '9.4.0',
        self::SQLITE => '3.38.0',
    ];

    /**
     * Tells whether the database of the connection supports the JSON functions of the filters: MySQL 5.7+, MariaDB
     * 10.2.3+, PostgreSQL 9.4+ or SQLite 3.38+.
     */
    public static function isJsonSearchSupported(Connection $connection): bool
    {
        $platform = self::platform($connection);
        if (null === $platform) {
            return false;
        }

        $version = self::version($connection, $platform);

        return null === $version || version_compare($version, self::MINIMUM_VERSIONS[$platform], '>=');
    }

    /**
     * Platform of the connection (one of the constants of this class), for the platform-specific SQL of the filters.
     *
     * @throws InvalidArgumentException when the platform has no JSON search support (see isJsonSearchSupported())
     */
    public static function jsonPlatform(Connection $connection, string $feature): string
    {
        $platform = self::platform($connection);
        if (null === $platform || !self::isJsonSearchSupported($connection)) {
            throw new InvalidArgumentException(\sprintf('%s requires native JSON support, which this %s version lacks.', $feature, self::getPlatformName($connection)));
        }

        return $platform;
    }

    public static function getPlatformName(Connection $connection): string
    {
        return match (self::platform($connection)) {
            self::MARIADB => 'MariaDB',
            self::MYSQL => 'MySQL',
            self::POSTGRESQL => 'PostgreSQL',
            self::SQLITE => 'SQLite',
            default => $connection->getDriverName(),
        };
    }

    private static function platform(Connection $connection): ?string
    {
        if ($connection instanceof MySqlConnection) {
            return $connection->isMaria() ? self::MARIADB : self::MYSQL;
        }

        return match ($connection->getDriverName()) {
            'pgsql' => self::POSTGRESQL,
            'sqlite' => self::SQLITE,
            default => null,
        };
    }

    /**
     * Version number of the server ("major.minor.patch"), null when it cannot be read.
     */
    private static function version(Connection $connection, string $platform): ?string
    {
        try {
            $version = $connection->getServerVersion();
        } catch (\Throwable) {
            return null;
        }

        // MariaDB may report "5.5.5-10.11.2-MariaDB": the MySQL compatibility prefix comes first
        $pattern = self::MARIADB === $platform ? '/^(?:5\.5\.5-)?(\d+)\.(\d+)(?:\.(\d+))?/' : '/^(\d+)(?:\.(\d+))?(?:\.(\d+))?/';
        if (1 !== preg_match($pattern, $version, $matches)) {
            return null;
        }

        return \sprintf('%d.%d.%d', $matches[1], $matches[2] ?? 0, $matches[3] ?? 0);
    }
}
