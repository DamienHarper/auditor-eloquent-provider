<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Eloquent\Tests\Auditing\Integrity;

use DH\Auditor\Integrity\EntryHasher;
use DH\Auditor\Provider\Eloquent\Auditing\Integrity\ChainHeads;
use DH\Auditor\Provider\Eloquent\Configuration;
use DH\Auditor\Provider\Eloquent\Tests\Fixtures\Model\Author;
use DH\Auditor\Provider\Eloquent\Tests\Fixtures\Model\Post;
use DH\Auditor\Provider\Eloquent\Tests\Traits\Schema\SchemaSetupTrait;
use Illuminate\Database\Capsule\Manager;
use Illuminate\Database\Connection;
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
        \assert($connection instanceof Connection);

        return $connection;
    }
}
