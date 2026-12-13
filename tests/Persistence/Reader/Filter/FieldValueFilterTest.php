<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Eloquent\Tests\Persistence\Reader\Filter;

use DH\Auditor\Exception\InvalidArgumentException;
use DH\Auditor\Provider\Eloquent\Persistence\Reader\Filter\FieldValueFilter;
use DH\Auditor\Provider\Eloquent\Persistence\Reader\Query;
use DH\Auditor\Reader\ValueSide;
use Illuminate\Database\Connection;
use Illuminate\Database\MySqlConnection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;

/**
 * Reading through the filter is covered by ReaderCriteriaTest.
 *
 * @internal
 */
#[Small]
final class FieldValueFilterTest extends TestCase
{
    public function testAccessors(): void
    {
        $filter = new FieldValueFilter('address.street', 'Main street', ValueSide::Old);

        $this->assertSame(Query::DIFFS, $filter->getName());
        $this->assertSame('address.street', $filter->getField());
        $this->assertSame('Main street', $filter->getValue());
        $this->assertSame(ValueSide::Old, $filter->getSide());
        $this->assertSame(ValueSide::New, new FieldValueFilter('title', 'x')->getSide());
    }

    public function testInvalidField(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid field name "ti"tle"');

        new FieldValueFilter('ti"tle', 'x');
    }

    public function testAnyOtherFieldName(): void
    {
        foreach (['2fa_enabled', 'list-price', 'address.street', 'prix unitaire'] as $field) {
            $this->assertSame($field, new FieldValueFilter($field, 'x')->getField());
        }
    }

    public function testNonFiniteValue(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('cannot be NAN nor INF');

        new FieldValueFilter('total', INF);
    }

    public function testGetSqlNeedsTheQuery(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new FieldValueFilter('title', 'x')->getSQL();
    }

    public function testUnsupportedPlatform(): void
    {
        $unsupported = $this->createStub(Connection::class);
        $unsupported->method('getDriverName')->willReturn('sqlsrv');

        $this->expectException(InvalidArgumentException::class);

        new FieldValueFilter('title', 'x')->getSQLForQuery(new Query('posts_audit', $unsupported, 'UTC'));
    }

    #[DataProvider('provideValuesAsJsonWritesThemCases')]
    public function testValuesAsJsonWritesThem(bool|float|int|string $value, string $text): void
    {
        $sqlite = $this->createStub(Connection::class);
        $sqlite->method('getDriverName')->willReturn('sqlite');
        $sql = new FieldValueFilter('address.street', $value)->getSQLForQuery(new Query('posts_audit', $sqlite, 'UTC'));

        $this->assertStringStartsWith('(schema_version >= 2 AND (', $sql['sql']);
        $this->assertContains($text, $sql['params']);
        $this->assertContains('$.changes."address.street".new', $sql['params'], 'A dotted field name is one member of the path.');
        $this->assertContains('$.changes."address.street".new.value', $sql['params']);
        $this->assertContains('$.changes."address.street".new.id', $sql['params']);
    }

    /**
     * @return iterable<string, array{bool|float|int|string, string}>
     */
    public static function provideValuesAsJsonWritesThemCases(): iterable
    {
        yield 'string' => ['Main street', 'Main street'];

        yield 'integer' => [42, '42'];

        yield 'float' => [1.5, '1.5'];

        yield 'float without fraction' => [2.0, '2'];

        yield 'float as JSON writes it' => [0.1 + 0.2, '0.30000000000000004'];

        yield 'true' => [true, 'true'];

        yield 'false' => [false, 'false'];
    }

    public function testPlatformSql(): void
    {
        $postgresql = $this->createStub(Connection::class);
        $postgresql->method('getDriverName')->willReturn('pgsql');
        $postgresql->method('getServerVersion')->willReturn('15.4');
        $sql = new FieldValueFilter('address.street', 'x', ValueSide::Old)->getSQLForQuery(new Query('posts_audit', $postgresql, 'UTC'));
        $this->assertStringContainsString('(CAST(diffs AS jsonb) #>> ARRAY[CAST(:', $sql['sql']);
        $this->assertStringNotContainsString('::', $sql['sql']);
        $this->assertContains('address.street', $sql['params'], 'A dotted field name is one key of the path.');
        $this->assertContains('old', $sql['params']);

        $mysql = $this->createStub(MySqlConnection::class);
        $mysql->method('getServerVersion')->willReturn('8.4.0');
        $sql = new FieldValueFilter('title', 'x')->getSQLForQuery(new Query('posts_audit', $mysql, 'UTC'));
        $this->assertStringContainsString('JSON_UNQUOTE(JSON_EXTRACT(diffs, :', $sql['sql']);
        $this->assertContains('$.changes."title".new.id', $sql['params']);

        // MariaDB matches the keys of a text column as json_encode() writes them
        $mariadb = $this->createStub(MySqlConnection::class);
        $mariadb->method('isMaria')->willReturn(true);
        $mariadb->method('getServerVersion')->willReturn('5.5.5-11.8.2-MariaDB');
        $sql = new FieldValueFilter('café', 'x')->getSQLForQuery(new Query('posts_audit', $mariadb, 'UTC'));
        $this->assertContains('$.changes."caf\u00e9".new', $sql['params']);
        $this->assertContains('$.changes."café".new', new FieldValueFilter('café', 'x')->getSQLForQuery(new Query('posts_audit', $mysql, 'UTC'))['params']);
    }

    public function testBooleansAlsoMatchTheirRawValue(): void
    {
        $sqlite = $this->createStub(Connection::class);
        $sqlite->method('getDriverName')->willReturn('sqlite');
        $true = new FieldValueFilter('active', true)->getSQLForQuery(new Query('posts_audit', $sqlite, 'UTC'));
        $this->assertContains('true', $true['params']);
        $this->assertContains('1', $true['params'], 'The raw old value of a boolean column.');
        $this->assertStringContainsString(' IN (:', $true['sql']);

        $false = new FieldValueFilter('active', false)->getSQLForQuery(new Query('posts_audit', $sqlite, 'UTC'));
        $this->assertContains('false', $false['params']);
        $this->assertContains('0', $false['params']);

        $string = new FieldValueFilter('active', 'true')->getSQLForQuery(new Query('posts_audit', $sqlite, 'UTC'));
        $this->assertStringNotContainsString(' IN (', $string['sql']);
        $this->assertNotContains('1', $string['params']);
    }
}
