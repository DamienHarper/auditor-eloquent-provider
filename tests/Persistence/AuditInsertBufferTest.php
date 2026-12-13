<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Eloquent\Tests\Persistence;

use DH\Auditor\Provider\Eloquent\Persistence\AuditInsertBuffer;
use DH\Auditor\Provider\Eloquent\Tests\Fixtures\CountingPdo;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[Small]
final class AuditInsertBufferTest extends TestCase
{
    private CountingPdo $pdo;

    protected function setUp(): void
    {
        $this->pdo = new CountingPdo('sqlite::memory:');
        $this->pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $this->pdo->exec('CREATE TABLE entries (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT, body TEXT)');
        $this->pdo->exec('CREATE TABLE others (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT)');
    }

    public function testRowsAreWrittenByFlush(): void
    {
        $buffer = new AuditInsertBuffer(1_000);
        $buffer->add($this->pdo, 'entries', ['a', 'x'], ['name', 'body']);
        $buffer->add($this->pdo, 'others', ['b'], ['name']);
        $buffer->add($this->pdo, 'entries', ['c', 'y'], ['name', 'body']);

        $this->assertCount(3, $buffer);
        $this->assertSame(0, $this->rows('entries'));

        $buffer->flush();

        $this->assertCount(0, $buffer);
        $this->assertSame([['a', 'x'], ['c', 'y']], $this->pdo->query('SELECT name, body FROM entries ORDER BY id')->fetchAll(\PDO::FETCH_NUM));
        $this->assertSame(1, $this->rows('others'));
        // one statement per table
        $this->assertSame(2, $this->pdo->prepared);
    }

    public function testRowsAreWrittenOnceTheBatchSizeIsReached(): void
    {
        $buffer = new AuditInsertBuffer(2);
        $buffer->add($this->pdo, 'others', ['a'], ['name']);
        $this->assertSame(0, $this->rows('others'));

        $buffer->add($this->pdo, 'others', ['b'], ['name']);

        $this->assertSame(2, $this->rows('others'));
        $this->assertCount(0, $buffer);
    }

    public function testAStatementHoldsAtMost99RowsOnSqlite(): void
    {
        $buffer = new AuditInsertBuffer(1_000);
        for ($i = 0; $i < 250; ++$i) {
            $buffer->add($this->pdo, 'others', ['row '.$i], ['name']);
        }

        $buffer->flush();

        $this->assertSame(250, $this->rows('others'));
        $this->assertSame(3, $this->pdo->prepared);
    }

    public function testAStatementHoldsAtMostOneMebibyteOfStrings(): void
    {
        $buffer = new AuditInsertBuffer(1_000);
        $large = str_repeat('é', 300_000); // 600,000 bytes
        for ($i = 0; $i < 3; ++$i) {
            $buffer->add($this->pdo, 'entries', ['row '.$i, $large], ['name', 'body']);
        }

        $buffer->flush();

        $this->assertSame(3, $this->rows('entries'));
        // 600 KB per row: a statement takes one row only
        $this->assertSame(3, $this->pdo->prepared);
    }

    public function testASingleRowIsWrittenByTheStatementOfTheCaller(): void
    {
        $statements = [];
        $prepared = [];
        $prepareRow = function (\PDO $pdo, string $table, array $columns) use (&$statements, &$prepared): \PDOStatement {
            $prepared[] = [$table, $columns];
            $statement = $pdo->prepare(\sprintf('INSERT INTO %s (%s) VALUES (%s)', $table, implode(', ', $columns), implode(', ', array_fill(0, \count($columns), '?'))));
            $this->assertInstanceOf(\PDOStatement::class, $statement);

            return $statements[$table] ??= $statement;
        };

        $buffer = new AuditInsertBuffer(1_000, $prepareRow);
        $buffer->add($this->pdo, 'entries', ['a', 'x'], ['name', 'body']);
        $buffer->add($this->pdo, 'others', ['b'], ['name']);
        $buffer->add($this->pdo, 'others', ['c'], ['name']);
        $buffer->flush();

        // one row of "entries": the statement of the caller; two rows of "others": a multi-row statement
        $this->assertSame([['entries', ['name', 'body']]], $prepared);
        $this->assertSame(2, $this->pdo->prepared);
        $this->assertSame([['a', 'x']], $this->pdo->query('SELECT name, body FROM entries')->fetchAll(\PDO::FETCH_NUM));
        $this->assertSame(2, $this->rows('others'));
    }

    public function testTheLastRowOfALargeBufferIsWrittenByTheStatementOfTheCaller(): void
    {
        $calls = 0;
        $buffer = new AuditInsertBuffer(1_000, function (\PDO $pdo, string $table) use (&$calls): \PDOStatement {
            ++$calls;
            $statement = $pdo->prepare('INSERT INTO '.$table.' (name) VALUES (?)');
            $this->assertInstanceOf(\PDOStatement::class, $statement);

            return $statement;
        });
        for ($i = 0; $i < 100; ++$i) {
            $buffer->add($this->pdo, 'others', ['row '.$i], ['name']);
        }

        $buffer->flush();

        // 99 rows, then 1
        $this->assertSame(100, $this->rows('others'));
        $this->assertSame(1, $calls);
    }

    public function testAFailureOfAnEarlyFlushIsThrownByTheNextFlush(): void
    {
        $buffer = new AuditInsertBuffer(1);
        $buffer->add($this->pdo, 'missing', ['a'], ['name']);
        // ignored: the commit is going to fail
        $buffer->add($this->pdo, 'others', ['b'], ['name']);

        $this->assertCount(0, $buffer);
        $this->assertSame(0, $this->rows('others'));

        try {
            $buffer->flush();
            $this->fail('The failure of the early flush is thrown.');
        } catch (\PDOException $pdoException) {
            $this->assertStringContainsString('missing', $pdoException->getMessage());
        }

        // the failure is reported once
        $buffer->flush();
        $this->assertCount(0, $buffer);
    }

    public function testTheFirstFailureIsKept(): void
    {
        $buffer = new AuditInsertBuffer(1_000);
        $buffer->fail(new \RuntimeException('first'));
        $buffer->fail(new \RuntimeException('second'));

        $this->expectExceptionMessage('first');

        $buffer->flush();
    }

    public function testAFailureDropsTheBufferedRows(): void
    {
        $buffer = new AuditInsertBuffer(1_000);
        $buffer->add($this->pdo, 'others', ['a'], ['name']);
        $buffer->fail(new \RuntimeException('failure'));

        $this->assertCount(0, $buffer);

        try {
            $buffer->flush();
            $this->fail('The failure is thrown.');
        } catch (\RuntimeException) {
        }

        $this->assertSame(0, $this->rows('others'));
    }

    public function testDiscardForgetsTheRowsAndTheFailure(): void
    {
        $buffer = new AuditInsertBuffer(1_000);
        $buffer->add($this->pdo, 'others', ['a'], ['name']);
        $buffer->discard();
        $buffer->flush();

        $this->assertSame(0, $this->rows('others'));

        $buffer->fail(new \RuntimeException('failure'));
        $buffer->discard();
        $buffer->flush();

        $this->assertSame(0, $this->pdo->prepared);
    }

    private function rows(string $table): int
    {
        $statement = $this->pdo->query('SELECT COUNT(*) FROM '.$table);
        $this->assertInstanceOf(\PDOStatement::class, $statement);

        return (int) $statement->fetchColumn();
    }
}
