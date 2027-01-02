<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Eloquent\Tests\Persistence\Reader;

use DH\Auditor\Exception\InvalidArgumentException;
use DH\Auditor\Model\Entry;
use DH\Auditor\Provider\Eloquent\Persistence\Reader\Query;
use DH\Auditor\Provider\Eloquent\Persistence\Reader\Reader;
use DH\Auditor\Provider\Eloquent\Tests\Fixtures\Model\Author;
use DH\Auditor\Provider\Eloquent\Tests\Traits\Schema\BlogSchemaSetupTrait;
use Illuminate\Container\Container;
use Illuminate\Database\Connection;
use Illuminate\Database\Connectors\ConnectionFactory;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;

/**
 * Query::iterate() on tables larger than one of its batches.
 *
 * @internal
 */
#[Small]
final class QueryIterateTest extends TestCase
{
    use BlogSchemaSetupTrait;

    public function testIterateReadsLargeTablesInTheOrderOfTheQuery(): void
    {
        // more rows than one batch of iterate(), by groups of seven of the same instant (cut by the end of each batch),
        // some without transaction id
        $this->addEntries($this->authorQuery(), 2_345);

        $orders = [
            'default order' => static fn (Query $query): Query => $query,
            'ascending ids' => static fn (Query $query): Query => $query->resetOrderBy()->addOrderBy(Query::ID, 'ASC'),
            'ascending dates' => static fn (Query $query): Query => $query->resetOrderBy()->addOrderBy(Query::CREATED_AT, 'ASC')->addOrderBy(Query::ID, 'ASC'),
            'order of the root histories' => static fn (Query $query): Query => $query
                ->sortNullTransactionIdAsEmpty()
                ->resetOrderBy()
                ->addOrderBy(Query::CREATED_AT, 'DESC')
                ->addOrderBy(Query::TRANSACTION_ID, 'DESC')
                ->addOrderBy(Query::ID, 'DESC'),
            'transaction ids, nulls sorted by the platform' => static fn (Query $query): Query => $query
                ->resetOrderBy()
                ->addOrderBy(Query::CREATED_AT, 'DESC')
                ->addOrderBy(Query::TRANSACTION_ID, 'DESC')
                ->addOrderBy(Query::ID, 'DESC'),
            'mixed directions' => static fn (Query $query): Query => $query->resetOrderBy()->addOrderBy(Query::CREATED_AT, 'DESC')->addOrderBy(Query::ID, 'ASC'),
            'limit and offset' => static fn (Query $query): Query => $query->limit(1_500, 700),
            'limit and offset past the end' => static fn (Query $query): Query => $query->limit(1_500, 1_900),
            'order not ending with the id' => static fn (Query $query): Query => $query->resetOrderBy()->addOrderBy(Query::OBJECT_ID, 'DESC'),
            // without the id, tied rows come in any order: none may be lost nor read twice
            'order by date alone' => static fn (Query $query): Query => $query->resetOrderBy()->addOrderBy(Query::CREATED_AT, 'DESC'),
        ];

        foreach ($orders as $name => $order) {
            $expected = \array_map(static fn (Entry $entry): int => (int) $entry->id, $order($this->authorQuery())->execute());
            $rows = iterator_to_array($order($this->authorQuery())->iterate());

            $ids = \array_map(static fn (array $row): int => is_numeric($row['id']) ? (int) $row['id'] : 0, $rows);
            if (\in_array($name, ['order by date alone', 'order not ending with the id'], true)) {
                sort($expected);
                sort($ids);
            }

            $this->assertSame($expected, $ids, $name);
            $this->assertSame(array_keys($expected), array_keys($rows), $name.': keys follow each other across batches.');
        }
    }

    public function testIterateReadsAnUpgradedLegacyTable(): void
    {
        // the entries written before schema v2 keep their transaction in transaction_hash: every entry here
        $this->addEntries($this->authorQuery(), 2_345);
        $connection = $this->authorQuery()->getConnection();
        $connection->statement('ALTER TABLE authors_audit ADD transaction_hash VARCHAR(40) NULL');
        $connection->update('UPDATE authors_audit SET transaction_hash = COALESCE(transaction_id, ?), transaction_id = NULL', [mb_str_pad('LEGACY', 26, '0')]);

        $order = static fn (Query $query): Query => $query
            ->sortNullTransactionIdAsEmpty()
            ->resetOrderBy()
            ->addOrderBy(Query::CREATED_AT, 'DESC')
            ->addOrderBy(Query::TRANSACTION_ID, 'DESC')
            ->addOrderBy(Query::ID, 'DESC')
        ;
        $expected = \array_map(static fn (Entry $entry): int => (int) $entry->id, $order($this->authorQuery())->execute());
        $ids = \array_map(static fn (array $row): int => is_numeric($row['id']) ? (int) $row['id'] : 0, iterator_to_array($order($this->authorQuery())->iterate()));

        $this->assertSame($expected, $ids);
    }

    public function testIterateReadsByBatches(): void
    {
        $connection = $this->sqlite();
        $connection->statement('CREATE TABLE authors_audit (id INTEGER PRIMARY KEY AUTOINCREMENT, object_id VARCHAR(255) NOT NULL, created_at DATETIME NOT NULL)');
        foreach (array_chunk(range(0, 2_499), 100) as $chunk) {
            $connection->table('authors_audit')->insert(\array_map(static fn (int $i): array => ['object_id' => (string) $i, 'created_at' => '2020-01-01 00:00:00'], $chunk));
        }

        $query = new Query('authors_audit', $connection, 'UTC')->addOrderBy(Query::CREATED_AT)->addOrderBy(Query::ID);
        $this->assertSame(3, $this->selects($connection, static fn (): int => \count(iterator_to_array($query->iterate()))), 'Rows are read by batches of 1,000.');
        $this->assertCount(2_500, iterator_to_array($query->iterate()));

        $this->assertSame(1, $this->selects($connection, static fn (): int => \count(iterator_to_array(new Query('authors_audit', $connection, 'UTC')->addOrderBy(Query::OBJECT_ID)->iterate()))), 'An order that does not end with the id is read in one statement.');
        $this->assertSame(1, $this->selects($connection, static fn (): int => \count(iterator_to_array((clone $query)->limit(1_000)->iterate()))), 'No statement is run past the limit.');
        $this->assertCount(1_000, iterator_to_array((clone $query)->limit(1_000)->iterate()));
    }

    public function testIterateNeedsTheColumnsItPagesBy(): void
    {
        // SQLite returns the column names as the table declares them
        $connection = $this->sqlite();
        $connection->statement('CREATE TABLE authors_audit (ID INTEGER PRIMARY KEY AUTOINCREMENT, object_id VARCHAR(255) NOT NULL)');
        foreach (array_chunk(range(0, 1_000), 100) as $chunk) {
            $connection->table('authors_audit')->insert(\array_map(static fn (int $i): array => ['object_id' => (string) $i], $chunk));
        }

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The rows of "authors_audit" have no "id" column to page by.');
        iterator_to_array(new Query('authors_audit', $connection, 'UTC')->addOrderBy(Query::ID)->iterate());
    }

    private function authorQuery(): Query
    {
        return new Reader($this->provider)->createQuery(Author::class, ['page_size' => null]);
    }

    private function sqlite(): Connection
    {
        $connection = new ConnectionFactory(new Container())->make(['driver' => 'sqlite', 'database' => ':memory:'], 'iterate');
        $this->assertInstanceOf(Connection::class, $connection);

        return $connection;
    }

    /**
     * Number of SELECT statements $read runs.
     */
    private function selects(Connection $connection, callable $read): int
    {
        $connection->flushQueryLog();
        $connection->enableQueryLog();

        try {
            $read();
        } finally {
            $connection->disableQueryLog();
        }

        return \count(array_filter($connection->getQueryLog(), static fn (array $log): bool => str_starts_with(mb_strtolower($log['query']), 'select')));
    }

    /**
     * Adds $count entries copied from the most recent one, by groups of seven of the same instant; one in three has no
     * transaction id.
     */
    private function addEntries(Query $query, int $count): void
    {
        $connection = $query->getConnection();
        $model = (array) $connection->table($query->getTable())->orderByDesc('id')->first();
        $this->assertNotSame([], $model);
        unset($model['id']);
        $columns = array_keys($model);

        $base = new \DateTimeImmutable('2020-01-01 00:00:00');
        foreach (array_chunk(range(0, $count - 1), 500) as $chunk) {
            $values = [];
            $params = [];
            foreach ($chunk as $i) {
                $values[] = '('.implode(', ', array_fill(0, \count($columns), '?')).')';
                $row = [
                    'transaction_id' => 0 === $i % 3 ? null : \sprintf('W%025d', $i % 4),
                    'created_at' => $base->modify(\sprintf('-%d seconds', intdiv($i, 7)))->format('Y-m-d H:i:s'),
                ] + $model;
                foreach ($columns as $column) {
                    $params[] = $row[$column];
                }
            }

            $connection->insert(\sprintf('INSERT INTO %s (%s) VALUES %s', $query->getTable(), implode(', ', $columns), implode(', ', $values)), $params);
        }
    }
}
