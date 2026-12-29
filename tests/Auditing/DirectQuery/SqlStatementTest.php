<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Eloquent\Tests\Auditing\DirectQuery;

use DH\Auditor\Provider\Eloquent\Auditing\DirectQuery\SqlStatement;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[Small]
final class SqlStatementTest extends TestCase
{
    #[DataProvider('provideMayWriteCases')]
    public function testMayWrite(string $sql, bool $expected): void
    {
        $this->assertSame($expected, SqlStatement::mayWrite($sql));
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function provideMayWriteCases(): iterable
    {
        yield 'update' => ['UPDATE post SET title = ?', true];

        yield 'delete, lowercase' => ['delete from post', true];

        yield 'truncate' => ['TRUNCATE post', true];

        yield 'cte' => ['WITH c AS (SELECT 1) DELETE FROM post', true];

        yield 'after spaces and comments' => ["  -- a comment\n /* another */ UPDATE post SET title = ?", true];

        yield 'select' => ['SELECT * FROM post', false];

        yield 'insert' => ['INSERT INTO post VALUES (1)', true];

        yield 'replace' => ['replace into post values (1)', true];

        yield 'savepoint' => ['SAVEPOINT DOCTRINE_2', false];

        yield 'comment only' => ['-- UPDATE', false];
    }

    public function testUpdateOfDql(): void
    {
        // as written by the SqlWalker of the ORM: no alias, columns qualified by the table name
        $statement = SqlStatement::parse("UPDATE post SET title = ?, body = 'a ? b' WHERE post.id = ? AND post.author_id IN (SELECT id FROM author WHERE fullname = ?)", false);

        $this->assertInstanceOf(SqlStatement::class, $statement);
        $this->assertSame(SqlStatement::UPDATE, $statement->kind);
        $this->assertSame('post', $statement->table);
        $this->assertSame(['post'], $statement->tables);
        $this->assertSame('post', $statement->tableSql);
        $this->assertNull($statement->alias);
        $this->assertSame('post.id = ? AND post.author_id IN (SELECT id FROM author WHERE fullname = ?)', $statement->where);
        $this->assertSame([2, 3], $statement->whereParameters, 'The "?" of a string literal is no parameter.');
        $this->assertNull($statement->tail);
        $this->assertSame(['title', 'body'], $statement->assignedColumns);
        $this->assertNull($statement->unsupported);
    }

    public function testUpdateWithAliasSchemaAndTail(): void
    {
        $statement = SqlStatement::parse('update `blog`.`Post` p set p.title = :title where p.id > :id order by p.id limit 5', true);

        $this->assertInstanceOf(SqlStatement::class, $statement);
        $this->assertSame('blog.post', $statement->table);
        $this->assertSame('`blog`.`Post`', $statement->tableSql);
        $this->assertSame('p', $statement->alias);
        $this->assertSame('p.id > :id', $statement->where);
        $this->assertSame('order by p.id limit 5', $statement->tail);
        $this->assertSame(['id'], $statement->whereParameters);
        $this->assertSame(['title'], $statement->assignedColumns, 'The qualifier of an assigned column is left out.');
    }

    public function testDelete(): void
    {
        $statement = SqlStatement::parse('DELETE FROM post WHERE id = ?', false);

        $this->assertInstanceOf(SqlStatement::class, $statement);
        $this->assertSame(SqlStatement::DELETE, $statement->kind);
        $this->assertSame('post', $statement->table);
        $this->assertSame('id = ?', $statement->where);
        $this->assertSame([1], $statement->whereParameters);
        $this->assertNull($statement->unsupported);
    }

    public function testDeleteWithoutCondition(): void
    {
        $statement = SqlStatement::parse('DELETE FROM post', false);

        $this->assertInstanceOf(SqlStatement::class, $statement);
        $this->assertNull($statement->where);
        $this->assertNull($statement->unsupported);
    }

    public function testDeleteWithTailAndSubquery(): void
    {
        $statement = SqlStatement::parse('DELETE FROM post WHERE id IN (SELECT id FROM post WHERE title = ?) ORDER BY id LIMIT 5;', true);

        $this->assertInstanceOf(SqlStatement::class, $statement);
        $this->assertSame('id IN (SELECT id FROM post WHERE title = ?)', $statement->where, 'The WHERE of a subquery is not the one of the statement.');
        $this->assertSame('ORDER BY id LIMIT 5', $statement->tail, 'The final ";" is left out.');
        $this->assertSame([1], $statement->whereParameters);
        $this->assertNull($statement->unsupported);
    }

    public function testUpdateWithAliasAndFinalSemicolon(): void
    {
        $statement = SqlStatement::parse('UPDATE post AS p SET p.title = COALESCE(p.body, ?), p.body = ? WHERE p.id = ?;', false);

        $this->assertInstanceOf(SqlStatement::class, $statement);
        $this->assertSame('p', $statement->alias);
        $this->assertSame(['title', 'body'], $statement->assignedColumns, 'The "," of a function call separates no assignment.');
        $this->assertSame('p.id = ?', $statement->where);
        $this->assertSame([3], $statement->whereParameters);
        $this->assertNull($statement->unsupported);
    }

    /**
     * @param list<string> $tables
     */
    #[DataProvider('provideStatementsThatCannotBeReadCases')]
    public function testStatementsThatCannotBeRead(string $sql, string $reason, array $tables): void
    {
        $statement = SqlStatement::parse($sql, false);

        $this->assertInstanceOf(SqlStatement::class, $statement);
        $this->assertSame($reason, $statement->unsupported);
        $this->assertSame($tables, $statement->tables);
    }

    /**
     * @return iterable<string, array{string, string, list<string>}>
     */
    public static function provideStatementsThatCannotBeReadCases(): iterable
    {
        yield 'update without table' => ['UPDATE SET title = ?', 'its table could not be read', []];

        yield 'delete without table' => ['DELETE FROM WHERE id = ?', 'its table could not be read', []];

        yield 'empty where of an update' => ['UPDATE post SET title = ? WHERE', 'its WHERE clause is empty', ['post']];

        yield 'empty where of a delete' => ['DELETE FROM post WHERE LIMIT 5', 'its WHERE clause is empty', ['post']];

        yield 'several deletes' => ['DELETE FROM post WHERE id = ?; DELETE FROM author', 'it holds several statements', ['post', 'author']];

        yield 'tables of a list' => ['DELETE p, a FROM post p, author a WHERE a.id = p.author_id', 'it deletes from several tables', ['p', 'a', 'author', 'post']];
    }

    public function testCommentsQuotedNamesAndReturning(): void
    {
        $statement = SqlStatement::parse("/* c */ -- x\n UPDATE \"Post\" SET \"Title\" = $1::text WHERE id = ? RETURNING *", false);

        $this->assertInstanceOf(SqlStatement::class, $statement);
        $this->assertSame('post', $statement->table);
        $this->assertSame('"Post"', $statement->tableSql);
        $this->assertSame(['title'], $statement->assignedColumns);
        $this->assertSame('id = ?', $statement->where);
        $this->assertSame([1], $statement->whereParameters, 'A "::" cast is no named parameter.');
        $this->assertNull($statement->tail, 'RETURNING is left out.');
        $this->assertTrue($statement->returning);

        $statement = SqlStatement::parse("DELETE FROM post WHERE title = 'returning' LIMIT 1", false);
        $this->assertInstanceOf(SqlStatement::class, $statement);
        $this->assertFalse($statement->returning);
    }

    public function testTheParametersOfReturningAreLeftOut(): void
    {
        $statement = SqlStatement::parse('UPDATE post SET title = ? WHERE id = ? RETURNING id, ? AS tag', false);
        $this->assertInstanceOf(SqlStatement::class, $statement);
        $this->assertSame([2], $statement->whereParameters);

        $statement = SqlStatement::parse('UPDATE post SET title = :title WHERE id = :id ORDER BY id LIMIT :max RETURNING :tag', false);
        $this->assertInstanceOf(SqlStatement::class, $statement);
        $this->assertSame(['id', 'max'], $statement->whereParameters);
        $this->assertSame('ORDER BY id LIMIT :max', $statement->tail);
    }

    /**
     * These statements are read all the same: their table, their columns and the number of rows they change are known.
     */
    #[TestWith(['UPDATE ONLY post SET title = ? WHERE id = ?', 'it names ONLY (PostgreSQL): the rows of the inheriting tables would be read with its condition', ['title']])]
    #[TestWith(['DELETE FROM ONLY "Post" WHERE id = ?', 'it names ONLY (PostgreSQL): the rows of the inheriting tables would be read with its condition', []])]
    #[TestWith(['UPDATE OR REPLACE post SET title = (SELECT title FROM archive)', 'UPDATE OR REPLACE (SQLite) deletes the rows its changes conflict with', ['title']])]
    #[TestWith(['update or fail post SET title = ?', 'UPDATE OR FAIL (SQLite) keeps the changes made before an error', ['title']])]
    #[TestWith(['UPDATE OR ROLLBACK post SET title = ?', null, ['title']])]
    public function testAStatementReadThatCannotBeAudited(string $sql, ?string $refused, array $columns): void
    {
        $statement = SqlStatement::parse($sql, false);

        $this->assertInstanceOf(SqlStatement::class, $statement);
        $this->assertNull($statement->unsupported);
        $this->assertSame($refused, $statement->refused);
        $this->assertSame(['post'], $statement->tables);
        $this->assertSame($columns, $statement->assignedColumns);
    }

    public function testIsDistinctFromIsNoUpdateFrom(): void
    {
        $statement = SqlStatement::parse('UPDATE post SET title = ? WHERE body IS NOT DISTINCT FROM ? AND title is distinct from ?', false);

        $this->assertInstanceOf(SqlStatement::class, $statement);
        $this->assertNull($statement->unsupported);
        $this->assertSame('body IS NOT DISTINCT FROM ? AND title is distinct from ?', $statement->where);
        $this->assertSame([2, 3], $statement->whereParameters);
    }

    /**
     * @param null|list<string> $columns
     */
    #[DataProvider('provideInsertsCases')]
    public function testInserts(string $sql, string $table, ?array $columns, ?int $rows, bool $ignoresConflicts = false, bool $returning = false): void
    {
        $statement = SqlStatement::parse($sql, false);

        $this->assertInstanceOf(SqlStatement::class, $statement);
        $this->assertSame(SqlStatement::INSERT, $statement->kind);
        $this->assertNull($statement->unsupported);
        $this->assertSame($table, $statement->table);
        $this->assertSame([$table], $statement->tables);
        $this->assertSame($columns, $statement->insertedColumns);
        $this->assertSame($rows, $statement->insertedRows);
        $this->assertSame($ignoresConflicts, $statement->ignoresConflicts);
        $this->assertSame($returning, $statement->returning);
    }

    /**
     * @return iterable<string, array{0: string, 1: string, 2: null|list<string>, 3: null|int, 4?: bool, 5?: bool}>
     */
    public static function provideInsertsCases(): iterable
    {
        yield 'values' => ['INSERT INTO post (title, "Body") VALUES (?, ?)', 'post', ['title', 'body'], 1];

        yield 'several rows' => ["insert into Post (title) values ('a'), ((SELECT 'b')), (concat('c', ?))", 'post', ['title'], 3];

        yield 'every column' => ['INSERT INTO blog.post VALUES (1, 2)', 'blog.post', null, 1];

        yield 'mysql rows' => ['INSERT LOW_PRIORITY INTO post (title) VALUES ROW(?), ROW(?) AS new', 'post', ['title'], 2];

        yield 'without into' => ['INSERT post (title) VALUE (?)', 'post', ['title'], 1];

        yield 'select' => ['INSERT INTO post (title) SELECT fullname FROM author WHERE id IN (?, ?)', 'post', ['title'], null];

        yield 'parenthesized select' => ['INSERT INTO post (SELECT * FROM archive)', 'post', null, null];

        yield 'cte select' => ['INSERT INTO post (title) WITH a AS (SELECT 1) SELECT * FROM a', 'post', ['title'], null];

        yield 'default values' => ['INSERT INTO post DEFAULT VALUES', 'post', [], 1];

        yield 'values in a query' => ['INSERT INTO post (title) VALUES (?) UNION SELECT title FROM archive', 'post', ['title'], null];

        yield 'identity' => ['INSERT INTO post (id) OVERRIDING SYSTEM VALUE VALUES (1), (2)', 'post', ['id'], 2];

        yield 'partition' => ['INSERT INTO post PARTITION (p0, p1) (id) VALUES (1)', 'post', ['id'], 1];

        yield 'no column' => ['INSERT INTO post () VALUES ()', 'post', [], 1];

        yield 'mysql ignore' => ['INSERT IGNORE INTO post (title) VALUES (?)', 'post', ['title'], 1, true];

        yield 'sqlite ignore' => ['INSERT OR IGNORE INTO post (title) VALUES (?)', 'post', ['title'], 1, true];

        yield 'do nothing' => ['INSERT INTO post AS p (id) VALUES (?) ON CONFLICT (id) WHERE p.id > 0 DO NOTHING RETURNING id', 'post', ['id'], 1, true, true];

        yield 'returning' => ['INSERT INTO post (title) VALUES (?) RETURNING *;', 'post', ['title'], 1, false, true];
    }

    #[DataProvider('provideUnsupportedInsertsCases')]
    public function testUnsupportedInserts(string $sql, string $reason): void
    {
        $statement = SqlStatement::parse($sql, true);

        $this->assertInstanceOf(SqlStatement::class, $statement);
        $this->assertSame(SqlStatement::INSERT, $statement->kind);
        $this->assertSame('post', $statement->table);
        $this->assertSame($reason, $statement->unsupported);
        if ('it holds several statements' !== $reason) {
            $this->assertSame(['post'], $statement->tables, 'An INSERT writes to its table only, whatever it reads.');
        }
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function provideUnsupportedInsertsCases(): iterable
    {
        yield 'replace' => ['REPLACE INTO post (id) SELECT id FROM author', 'it replaces the rows its rows conflict with (REPLACE), deleting them'];

        yield 'or replace' => ['INSERT OR REPLACE INTO post (id) VALUES (?)', 'it replaces the rows its rows conflict with (REPLACE), deleting them'];

        yield 'or fail' => ['INSERT OR FAIL INTO post (id) VALUES (?)', 'INSERT OR FAIL (SQLite) keeps the rows inserted before an error'];

        yield 'on duplicate key' => ['INSERT INTO post (id) VALUES (?) ON DUPLICATE KEY UPDATE title = VALUES(title)', 'it updates the rows its rows conflict with (ON DUPLICATE KEY UPDATE)'];

        yield 'do update' => ['INSERT INTO post (id) VALUES (?) ON CONFLICT (id) DO UPDATE SET title = excluded.title', 'it updates the rows its rows conflict with (ON CONFLICT DO UPDATE)'];

        yield 'set' => ['INSERT INTO post SET title = ?', 'its values could not be read (INSERT … SET)'];

        yield 'columns' => ['INSERT INTO post (title + 1) VALUES (?)', 'its columns could not be read'];

        yield 'trailing comma' => ['INSERT INTO post (title,) VALUES (?)', 'its columns could not be read'];

        yield 'values' => ['INSERT INTO post (title) FROM author', 'its values could not be read'];

        yield 'several statements' => ['INSERT INTO post (title) VALUES (?); DELETE FROM author', 'it holds several statements'];
    }

    public function testAnInsertInACte(): void
    {
        $statement = SqlStatement::parse('WITH a AS (SELECT 1) INSERT INTO post (title) SELECT * FROM a', false);

        $this->assertInstanceOf(SqlStatement::class, $statement);
        $this->assertSame(SqlStatement::INSERT, $statement->kind);
        $this->assertSame('it starts with a CTE (WITH …)', $statement->unsupported);
        $this->assertSame(['post'], $statement->tables);
        $this->assertNull(SqlStatement::parse("WITH a AS (SELECT 1) SELECT INSERT('abc', 1, 1, 'x'), REPLACE(title, 'a', 'b') FROM post", true), 'Functions.');
    }

    #[TestWith(['MERGE INTO post p USING archive a ON p.id = a.id WHEN MATCHED THEN DELETE'])]
    #[TestWith(['WITH x AS (SELECT 1) MERGE INTO post USING x ON true WHEN MATCHED THEN DELETE'])]
    public function testAMerge(string $sql): void
    {
        $statement = SqlStatement::parse($sql, false);

        $this->assertInstanceOf(SqlStatement::class, $statement);
        $this->assertTrue(SqlStatement::mayWrite($sql));
        $this->assertSame(SqlStatement::MERGE, $statement->kind);
        $this->assertNotNull($statement->unsupported);
        $this->assertSame(['post'], $statement->tables, 'The others are read.');
    }

    /**
     * @param list<string> $tables
     */
    #[TestWith(['WITH a AS (SELECT * FROM archive) INSERT INTO blog.post SELECT * FROM a JOIN b ON true ON CONFLICT (id) DO UPDATE SET id = 1', SqlStatement::INSERT, ['blog.post']])]
    #[TestWith(['WITH a AS (INSERT INTO log (id) VALUES (1) RETURNING id) INSERT INTO post SELECT * FROM a', SqlStatement::INSERT, ['log', 'post']])]
    #[TestWith(['WITH a AS (INSERT INTO log (id) VALUES (1) RETURNING id) SELECT * FROM a', SqlStatement::INSERT, ['log']])]
    #[TestWith(['WITH a AS (SELECT 1) REPLACE INTO post SELECT * FROM a', SqlStatement::INSERT, ['post']])]
    #[TestWith(['WITH a AS (INSERT INTO log (id) VALUES (1) RETURNING id) DELETE FROM post WHERE id IN (SELECT id FROM a)', SqlStatement::INSERT, ['a', 'log', 'post']])]
    public function testTheTablesWrittenAfterACte(string $sql, string $kind, array $tables): void
    {
        $statement = SqlStatement::parse($sql, false);

        $this->assertInstanceOf(SqlStatement::class, $statement);
        $this->assertSame($kind, $statement->kind);
        $actual = $statement->tables;
        sort($actual);
        $this->assertSame($tables, $actual);
    }

    public function testTheClausesOfAnInsert(): void
    {
        $statement = SqlStatement::parse("/* a */ INSERT INTO post (title) VALUES ('RETURNING') ON CONFLICT DO NOTHING RETURNING id, \"Title\" AS t; -- end", false);

        $this->assertInstanceOf(SqlStatement::class, $statement);
        $this->assertSame("INSERT INTO post (title) VALUES ('RETURNING') ON CONFLICT DO NOTHING", $statement->insertSql);
        $this->assertSame('id, "Title" AS t', $statement->returningSql);

        $statement = SqlStatement::parse('INSERT INTO post DEFAULT VALUES;', false);
        $this->assertInstanceOf(SqlStatement::class, $statement);
        $this->assertSame('INSERT INTO post DEFAULT VALUES', $statement->insertSql);
        $this->assertNull($statement->returningSql);
    }

    #[TestWith(['INSERT INTO blog.Post (id) VALUES (1)', 'blog.post'])]
    #[TestWith(['/* a */ replace low_priority into `post` values (1)', 'post'])]
    #[TestWith(['INSERT OR IGNORE INTO post (id) VALUES (1)', 'post'])]
    #[TestWith(['INSERT IGNORE post (id) VALUES (1)', 'post'])]
    #[TestWith(['UPDATE post SET id = 1', null])]
    #[TestWith(['INSERT INTO', null])]
    public function testInsertedTable(string $sql, ?string $table): void
    {
        $this->assertSame($table, SqlStatement::insertedTable($sql, true));
    }

    /**
     * @param null|list<array{?string}|int|string> $values
     */
    #[DataProvider('provideInsertedValuesCases')]
    public function testInsertedValues(string $sql, ?array $values): void
    {
        $this->assertSame($values, SqlStatement::insertedValues($sql, 'id', true));
    }

    /**
     * @return iterable<string, array{string, null|list<array{?string}|int|string>}>
     */
    public static function provideInsertedValuesCases(): iterable
    {
        yield 'parameters' => ['INSERT INTO post (title, id) VALUES (?, ?), (concat(?, ?), ?)', [2, 5]];

        yield 'named parameters' => ['INSERT INTO post (id, `title`) VALUES (:a, :b), (:c, ?) AS new', ['a', 'c']];

        yield 'numbers' => ['INSERT INTO post (`ID`, title) VALUES (12, ?), ( 13 , ?)', [['12'], ['13']]];

        yield 'rows' => ['INSERT INTO post (id) VALUES ROW(?), ROW(?)', [1, 2]];

        yield 'string' => ["INSERT INTO post (id) VALUES ('a')", null];

        yield 'expression' => ['INSERT INTO post (id) VALUES (? + 1)', null];

        yield 'negative number' => ['INSERT INTO post (id) VALUES (-1)', null];

        yield 'function' => ['INSERT INTO post (id) VALUES (?), (uuid_to_bin(?))', null];

        yield 'generated' => ['INSERT INTO post (id) VALUES (NULL), (default), (?)', [[null], [null], 1]];

        yield 'select' => ['INSERT INTO post (id) SELECT id FROM archive', null];

        yield 'another column' => ['INSERT INTO post (title) VALUES (?)', null];

        yield 'no column' => ['INSERT INTO post VALUES (?)', null];
    }

    /**
     * @param null|array{bool, list<?string>} $expected
     */
    #[TestWith(['id', [false, ['id']]])]
    #[TestWith(['"id", Title, "A ""b"""', [false, ['id', 'title', 'A "b"']]])]
    #[TestWith(['*', [true, []]])]
    #[TestWith(['*, id', [true, ['id']]])]
    #[TestWith(['post.id, id + 1 AS next, count(a, b), title::text, title t', [false, ['id', 'next', null, null, null]]])]
    #[TestWith(['id, *', null])]
    #[TestWith(['post.*', null])]
    public function testReturnedNames(string $returningSql, ?array $expected): void
    {
        $this->assertSame($expected, SqlStatement::returnedNames($returningSql));
    }

    public function testBackslashEscapes(): void
    {
        // MySQL: the quote after the backslash does not end the literal, so the "?" is inside it
        $statement = SqlStatement::parse("UPDATE post SET title = 'it\\'s ?' WHERE id = ?", true);
        $this->assertInstanceOf(SqlStatement::class, $statement);
        $this->assertSame([1], $statement->whereParameters);
    }

    /**
     * @param list<string> $tables
     */
    #[DataProvider('provideUnsupportedStatementsCases')]
    public function testUnsupportedStatements(string $sql, string $kind, array $tables): void
    {
        $statement = SqlStatement::parse($sql, true);

        $this->assertInstanceOf(SqlStatement::class, $statement);
        $this->assertSame($kind, $statement->kind);
        $this->assertNotNull($statement->unsupported);
        foreach ($tables as $table) {
            $this->assertContains($table, $statement->tables);
        }
    }

    /**
     * @return iterable<string, array{string, SqlStatement::DELETE|SqlStatement::UPDATE, list<string>}>
     */
    public static function provideUnsupportedStatementsCases(): iterable
    {
        yield 'several tables deleted' => ['DELETE p FROM post p JOIN author a ON a.id = p.author_id WHERE a.fullname = ?', SqlStatement::DELETE, ['post', 'author']];

        yield 'join' => ["UPDATE post p JOIN author a ON a.id = p.author_id SET p.title = 'x'", SqlStatement::UPDATE, ['post', 'author']];

        yield 'update from' => ['UPDATE post SET title = author.fullname FROM author WHERE author.id = post.author_id', SqlStatement::UPDATE, ['post']];

        yield 'delete using' => ['DELETE FROM post USING author WHERE author.id = post.author_id', SqlStatement::DELETE, ['post']];

        yield 'cte' => ["WITH c AS (SELECT id FROM post) UPDATE post SET title = 'x' WHERE id IN (SELECT id FROM c)", SqlStatement::UPDATE, ['post', 'c']];

        yield 'truncate' => ['TRUNCATE TABLE post', SqlStatement::DELETE, ['post']];

        yield 'several statements' => ["UPDATE post SET title = 'x'; DELETE FROM author", SqlStatement::UPDATE, ['post', 'author']];

        yield 'row assignment' => ['UPDATE OR IGNORE post SET (title, body) = (?, ?)', SqlStatement::UPDATE, ['post']];
    }

    public function testAnUpdateFromWritesToItsTableOnly(): void
    {
        $statement = SqlStatement::parse('UPDATE author SET fullname = post.title FROM post WHERE post.author_id = author.id', false);

        $this->assertInstanceOf(SqlStatement::class, $statement);
        $this->assertSame(['author'], $statement->tables, 'The table only read is not one written to.');
    }

    public function testADataModifyingCte(): void
    {
        $statement = SqlStatement::parse('WITH d AS (DELETE FROM post WHERE id = ? RETURNING id) SELECT * FROM d', false);

        $this->assertInstanceOf(SqlStatement::class, $statement);
        $this->assertSame(SqlStatement::DELETE, $statement->kind);
        $this->assertContains('post', $statement->tables);
    }

    public function testOtherStatements(): void
    {
        $this->assertNull(SqlStatement::parse('WITH c AS (SELECT id FROM post) SELECT * FROM post WHERE id IN (SELECT id FROM c) FOR UPDATE', false), 'A locking read is no write.');
        $this->assertNull(SqlStatement::parse('WITH c AS (SELECT id FROM post) SELECT * FROM c FOR NO KEY UPDATE', false));
        $this->assertNull(SqlStatement::parse('SELECT * FROM post', false));
        $this->assertNull(SqlStatement::parse('ROLLBACK TO SAVEPOINT DOCTRINE_2', false));
        $this->assertNull(SqlStatement::parse('RELEASE SAVEPOINT DOCTRINE_2', false));
        $this->assertNull(SqlStatement::parse('', false));
    }

    public function testRedact(): void
    {
        $this->assertSame(
            'UPDATE post SET title = ?, body = ? , views = ? WHERE id = ? AND x = :x',
            SqlStatement::redact("UPDATE post SET title = 'secret', body = 'it''s' /* token */, views = 1.5 WHERE id = ? AND x = :x", false),
        );
        $this->assertSame('UPDATE t1 SET a = ?', SqlStatement::redact("UPDATE t1 SET a = 'it\\'s'", true), 'Names keep their digits.');
    }

    #[TestWith(['UPDATE t SET a = "hunter2", `b` = 0x1F WHERE id = 1e5', true, 'UPDATE t SET a = ?, `b` = ? WHERE id = ?'], 'MySQL')]
    #[TestWith(['UPDATE "t" SET a = $$it\'s; secret$$, b = $x$a$$b$x$ WHERE id = $1', false, 'UPDATE "t" SET a = ?, b = ? WHERE id = $?'], 'dollar quotes')]
    #[TestWith(["UPDATE t SET a = E'it\\'s secret', b = e'x''y' WHERE c = .5", false, 'UPDATE t SET a = ?, b = ? WHERE c = ?'], 'escaped strings of PostgreSQL')]
    #[TestWith(["UPDATE t SET a = X'1F', b2 = -1.5E-3, c = 0b11 LIMIT 10", false, 'UPDATE t SET a = X?, b2 = -?, c = ? LIMIT ?'], 'numbers')]
    public function testRedactTheLiteralsOfEachDatabase(string $sql, bool $backslashEscapes, string $expected): void
    {
        $this->assertSame($expected, SqlStatement::redact($sql, $backslashEscapes));
    }

    public function testAStringThatHoldsAKeywordIsNotRead(): void
    {
        $statement = SqlStatement::parse("UPDATE t SET a = E'\\' WHERE ', b = $\$ WHERE '$\$ WHERE id = ?", false);

        $this->assertSame('id = ?', $statement?->where);
        $this->assertSame(['a', 'b'], $statement->assignedColumns);
    }

    public function testBytesThatAreNotUtf8(): void
    {
        $statement = SqlStatement::parse("UPDATE posts SET title = 'caf\xE9' WHERE id = 1", true);
        $this->assertSame('posts', $statement?->table);
        $this->assertSame('id = 1', $statement->where);

        $this->assertSame('café', SqlStatement::parse('DELETE FROM Café', true)?->table);
    }

    public function testANameThatStartsWithADigit(): void
    {
        $this->assertSame('2fa_codes', SqlStatement::parse('DELETE FROM 2fa_codes', true)?->table);
    }

    public function testNormalize(): void
    {
        $this->assertSame('post', SqlStatement::normalize('`Post`'));
        $this->assertSame('blog.post', SqlStatement::normalize('"Blog"."Post"'));
        $this->assertSame('blog.post', SqlStatement::normalize('[blog].[post]'));
    }
}
