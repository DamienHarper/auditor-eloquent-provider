<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Eloquent\Tests\Auditing\Integrity;

use DH\Auditor\Integrity\EntryHasher;
use DH\Auditor\Provider\Eloquent\Auditing\Integrity\ChainHeads;
use DH\Auditor\Provider\Eloquent\Auditing\Integrity\KnownHeads;
use DH\Auditor\Provider\Eloquent\Configuration;
use DH\Auditor\Provider\Eloquent\Tests\Fixtures\Model\Author;
use DH\Auditor\Provider\Eloquent\Tests\Fixtures\Model\Post;
use DH\Auditor\Provider\Eloquent\Tests\Traits\Schema\SchemaSetupTrait;
use Illuminate\Database\Capsule\Manager;
use Illuminate\Database\Connection;
use Illuminate\Database\PostgresConnection;
use Illuminate\Database\SQLiteConnection;
use Illuminate\Database\SqlServerConnection;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[Small]
final class ChainHeadsTest extends TestCase
{
    use SchemaSetupTrait;

    public function testMissingHeadsStartTheChain(): void
    {
        $this->connection()->transaction(function (): void {
            $heads = $this->heads();
            $heads->lock($this->connection(), ['posts_audit', 'authors_audit']);
            $this->assertFalse($heads->hasMoved());
        });

        $this->assertSame([
            ['authors_audit', EntryHasher::GENESIS],
            ['posts_audit', EntryHasher::GENESIS],
        ], $this->storedHeads());
    }

    public function testLinkedEntriesMoveTheHead(): void
    {
        $row = ['schema_version' => 2, 'type' => 'insert', 'object_id' => '1', 'diffs' => '{}', 'created_at' => '2026-12-17 10:00:00.000000'];

        $this->connection()->transaction(function () use ($row): void {
            $heads = $this->heads();
            [$first, $previous] = $heads->link($this->connection(), 'authors_audit', $row);
            $this->assertSame(EntryHasher::GENESIS, $previous);
            $this->assertSame(EntryHasher::hash($row, EntryHasher::GENESIS), $first);

            [$second, $previous] = $heads->link($this->connection(), 'authors_audit', $row);
            $this->assertSame($first, $previous);
            $this->assertTrue($heads->hasMoved());

            $heads->save();
            $this->assertFalse($heads->hasMoved());
            $this->assertSame([['authors_audit', $second]], $this->storedHeads());
        });

        // a new transaction goes on from the saved head
        $this->connection()->transaction(function () use ($row): void {
            [, $previous] = $this->heads()->link($this->connection(), 'authors_audit', $row);
            $this->assertSame($this->storedHeads()[0][1], $previous);
        });
    }

    public function testHeadsAreLockedInATransactionOnly(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('in a database transaction');

        $this->heads()->lock($this->connection(), ['authors_audit']);
    }

    public function testAHeadWithoutHashIsRefused(): void
    {
        $this->connection()->table($this->chainTable())->insert(['audit_table' => 'authors_audit', 'hash' => 'forged', 'updated_at' => '2026-12-17 10:00:00']);

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('holds no hash');

        $this->connection()->transaction(fn () => $this->heads()->lock($this->connection(), ['authors_audit']));
    }

    public function testTheNextHashMovesNoHead(): void
    {
        $row = ['schema_version' => 2, 'type' => 'insert', 'object_id' => '1', 'diffs' => '{}', 'created_at' => '2026-12-17 10:00:00.000000'];

        $this->connection()->transaction(function () use ($row): void {
            $heads = $this->heads();
            [$hash, $previous] = $heads->next($this->connection(), 'authors_audit', $row);
            $this->assertSame([EntryHasher::hash($row, EntryHasher::GENESIS), EntryHasher::GENESIS], [$hash, $previous]);
            $this->assertFalse($heads->hasMoved());
            $this->assertSame([$hash, $previous], $heads->next($this->connection(), 'authors_audit', $row), 'The head is where it was.');

            $heads->move($this->connection(), 'authors_audit', $hash);
            $this->assertTrue($heads->hasMoved());
            $this->assertSame($hash, $heads->next($this->connection(), 'authors_audit', $row)[1]);
        });
    }

    public function testOnlyALockedHeadMoves(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('The chain head of "authors_audit" is not locked.');

        $this->heads()->move($this->connection(), 'authors_audit', EntryHasher::GENESIS);
    }

    public function testOnlyTheHeadsThatMovedAreSaved(): void
    {
        $row = ['schema_version' => 2, 'type' => 'insert', 'object_id' => '1', 'diffs' => '{}', 'created_at' => '2026-12-17 10:00:00.000000'];

        $this->connection()->transaction(function () use ($row): void {
            $heads = $this->heads();
            $heads->lock($this->connection(), ['authors_audit', 'posts_audit']);
            $this->connection()->table($this->chainTable())->update(['updated_at' => '2000-01-01 00:00:00']);

            $heads->link($this->connection(), 'authors_audit', $row);
            $heads->save();
            $this->assertSame(['authors_audit' => false, 'posts_audit' => true], $this->untouchedHeads());

            // saved heads are not written again
            $this->connection()->table($this->chainTable())->update(['updated_at' => '2000-01-01 00:00:00']);
            $heads->save();
            $this->assertSame(['authors_audit' => true, 'posts_audit' => true], $this->untouchedHeads());
        });
    }

    public function testTheDatabaseSortsTheHeadsInTheOrderTheyAreLocked(): void
    {
        $connection = $this->connection();
        if ($connection instanceof PostgresConnection) {
            $this->markTestSkipped('PostgreSQL locks no row on a conflict: the order of the upserts does not matter.');
        }

        // "_" sorts before the digits in most collations, after them in bytes
        $tables = ['a_audit', 'a1_audit', 'A2_audit', 'ab_audit'];
        $connection->transaction(fn () => $this->heads()->lock($connection, $tables));

        $sorted = $tables;
        usort($sorted, strcmp(...));
        $this->assertSame($sorted, array_column($this->storedHeads(), 0));
        if ($connection instanceof SQLiteConnection) {
            // the heads were created (upserted) in that order too
            $this->assertSame($sorted, $connection->table($this->chainTable())->orderBy('rowid')->pluck('audit_table')->all());
        }
    }

    public function testAnUnsupportedDatabaseIsRefused(): void
    {
        $pdo = $this->createStub(\PDO::class);
        $pdo->method('inTransaction')->willReturn(true);
        $connection = $this->createStub(SqlServerConnection::class);
        $connection->method('getPdo')->willReturn($pdo);
        $connection->method('getDriverName')->willReturn('sqlsrv');

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('needs MySQL, MariaDB, PostgreSQL or SQLite: the "sqlsrv" driver is not supported');

        $this->heads()->lock($connection, ['authors_audit']);
    }

    public function testAHeadThatCannotBeCreatedIsReported(): void
    {
        $connection = $this->connection();
        if (!$connection instanceof SQLiteConnection) {
            $this->markTestSkipped('The insert of the head is ignored by an SQLite trigger.');
        }

        $connection->statement(\sprintf('CREATE TRIGGER ignore_heads BEFORE INSERT ON %s BEGIN SELECT RAISE(IGNORE); END', $this->chainTable()));

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('The chain head of "authors_audit" could not be created.');

        $connection->transaction(fn () => $this->heads()->lock($connection, ['authors_audit']));
    }

    public function testAHeadDeletedSinceItWasFoundIsCreatedAgain(): void
    {
        $known = new KnownHeads();
        $lock = fn () => $this->connection()->transaction(fn () => new ChainHeads($this->chainTable(), $known)->lock($this->connection(), ['authors_audit']));
        $lock();
        $lock();
        $this->assertTrue($known->has($this->connection()->getPdo(), 'authors_audit'));
        $this->connection()->table($this->chainTable())->delete();

        $lock();
        $this->assertSame([['authors_audit', EntryHasher::GENESIS]], $this->storedHeads());
        $this->assertFalse($known->has($this->connection()->getPdo(), 'authors_audit'), 'Created again: known once a later transaction finds it.');
    }

    public function testAHeadFoundByANestedTransactionIsNotRemembered(): void
    {
        $known = new KnownHeads();
        $connection = $this->connection();
        $lock = fn () => $connection->transaction(fn () => new ChainHeads($this->chainTable(), $known)->lock($connection, ['authors_audit']));
        $lock();

        // the transaction around it may have created the head, and be rolled back
        $connection->transaction($lock);
        $this->assertFalse($known->has($connection->getPdo(), 'authors_audit'));

        $lock();
        $this->assertTrue($known->has($connection->getPdo(), 'authors_audit'));
    }

    public function testAHeadCreatedByATransactionRolledBackIsCreatedAgain(): void
    {
        $known = new KnownHeads();
        $connection = $this->connection();
        $connection->beginTransaction();
        new ChainHeads($this->chainTable(), $known)->lock($connection, ['authors_audit']);
        $connection->rollBack();

        $this->assertFalse($known->has($connection->getPdo(), 'authors_audit'), 'A head created by this transaction is not known yet.');
        $lock = fn () => $connection->transaction(fn () => new ChainHeads($this->chainTable(), $known)->lock($connection, ['authors_audit']));
        $lock();
        $this->assertSame([['authors_audit', EntryHasher::GENESIS]], $this->storedHeads());
        $this->assertFalse($known->has($connection->getPdo(), 'authors_audit'));

        $lock();
        $this->assertTrue($known->has($connection->getPdo(), 'authors_audit'), 'Found existing, then known.');
    }

    /**
     * Whether each head still has the updated_at written by the test.
     *
     * @return array<string, bool>
     */
    private function untouchedHeads(): array
    {
        $heads = [];
        foreach ($this->connection()->table($this->chainTable())->orderBy('audit_table')->get(['audit_table', 'updated_at']) as $row) {
            $row = (array) $row;
            $heads[(string) $row['audit_table']] = str_starts_with((string) $row['updated_at'], '2000-01-01');
        }

        return $heads;
    }

    private function createAndInitEloquentProvider(): void
    {
        $this->provider = $this->createEloquentProvider($this->createProviderConfiguration(['integrity' => true]));
    }

    private function configureEntities(): void
    {
        $this->provider->getConfiguration()->setEntities([
            Author::class => ['enabled' => true],
            Post::class => ['enabled' => true],
        ]);
    }

    private function setupEntitySchemas(): void
    {
        $schema = Manager::schema();
        $schema->create('authors', static function ($table): void {
            $table->increments('id');
        });
        $schema->create('posts', static function ($table): void {
            $table->increments('id');
        });
    }

    private function heads(): ChainHeads
    {
        return new ChainHeads($this->chainTable());
    }

    /**
     * @return list<array{string, string}>
     */
    private function storedHeads(): array
    {
        $heads = [];
        foreach ($this->connection()->table($this->chainTable())->orderBy('audit_table')->get(['audit_table', 'hash']) as $row) {
            $row = (array) $row;
            $heads[] = [(string) $row['audit_table'], mb_trim((string) $row['hash'])];
        }

        return $heads;
    }

    private function chainTable(): string
    {
        $configuration = $this->provider->getConfiguration();
        $this->assertInstanceOf(Configuration::class, $configuration);

        return $configuration->getChainTableName();
    }

    private function connection(): Connection
    {
        $connection = Manager::connection();
        $this->assertInstanceOf(Connection::class, $connection);

        return $connection;
    }
}
