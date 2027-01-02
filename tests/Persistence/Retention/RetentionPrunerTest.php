<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Eloquent\Tests\Persistence\Retention;

use DH\Auditor\Exception\InvalidArgumentException;
use DH\Auditor\Model\RetentionPolicy;
use DH\Auditor\Provider\Eloquent\Configuration;
use DH\Auditor\Provider\Eloquent\Persistence\Retention\RetentionPruner;
use DH\Auditor\Provider\Eloquent\Persistence\Schema\SchemaManager;
use DH\Auditor\Provider\Eloquent\Tests\Fixtures\Model\Author;
use DH\Auditor\Provider\Eloquent\Tests\Fixtures\Model\Comment;
use DH\Auditor\Provider\Eloquent\Tests\Fixtures\Model\Post;
use DH\Auditor\Provider\Eloquent\Tests\Fixtures\Model\Tag;
use DH\Auditor\Provider\Eloquent\Tests\Traits\Schema\BlogSchemaSetupTrait;
use Illuminate\Database\Capsule\Manager;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[Small]
final class RetentionPrunerTest extends TestCase
{
    use BlogSchemaSetupTrait;

    public function testNoPolicyAndNoDefaultCutoffDeletesNothing(): void
    {
        $this->insertEntries(Post::class, ['old' => 'P10Y', 'recent' => 'PT1M']);

        $this->assertSame([], $this->createPruner()->pruneEntity(Post::class, null, null));
        $this->assertSame(['old', 'recent'], $this->remainingEntries(Post::class));
    }

    public function testEmptyPolicyBehavesLikeNoPolicy(): void
    {
        $this->insertEntries(Post::class, ['old' => 'P10Y', 'recent' => 'PT1M']);

        $this->createPruner()->pruneEntity(Post::class, new RetentionPolicy(), null);

        $this->assertSame(['old', 'recent'], $this->remainingEntries(Post::class));
    }

    public function testDefaultCutoffAppliesToModelsWithoutPolicy(): void
    {
        $this->insertEntries(Post::class, ['older' => 'P40D', 'old' => 'P31D', 'recent' => 'P29D']);

        $pruner = $this->createPruner();
        $pruner->pruneEntity(Post::class, null, $pruner->now()->sub(new \DateInterval('P30D')));

        $this->assertSame(['recent'], $this->remainingEntries(Post::class));
    }

    public function testTheDefaultCutoffIsReadInTheTimezoneOfTheEntries(): void
    {
        $this->insertEntries(Post::class, ['old' => 'PT2H', 'recent' => 'PT30M']);

        $pruner = $this->createPruner();
        // one hour ago, given in a timezone far from the one of the entries
        $pruner->pruneEntity(Post::class, null, $pruner->now()->sub(new \DateInterval('PT1H'))->setTimezone(new \DateTimeZone('Pacific/Auckland')));

        $this->assertSame(['recent'], $this->remainingEntries(Post::class));
    }

    public function testMaxAgeOverridesALongerDefaultCutoff(): void
    {
        $this->insertEntries(Post::class, ['a' => 'P20D', 'b' => 'P3D', 'c' => 'P1D']);

        $pruner = $this->createPruner();
        $pruner->pruneEntity(Post::class, new RetentionPolicy('P2D'), $pruner->now()->sub(new \DateInterval('P30D')));

        $this->assertSame(['c'], $this->remainingEntries(Post::class));
    }

    public function testMaxAgeOverridesAShorterDefaultCutoff(): void
    {
        $this->insertEntries(Post::class, ['a' => 'P2Y', 'b' => 'P10D', 'c' => 'PT1M']);

        $pruner = $this->createPruner();
        $pruner->pruneEntity(Post::class, new RetentionPolicy('P1Y'), $pruner->now()->sub(new \DateInterval('P1D')));

        $this->assertSame(['b', 'c'], $this->remainingEntries(Post::class));
    }

    public function testMaxEntriesKeepsTheMostRecentEntries(): void
    {
        // "c" and "d" share the same creation date: the most recently inserted one ("d") wins the tie
        $this->insertEntries(Post::class, ['a' => 'P5D', 'b' => 'P4D', 'c' => 'P3D', 'd' => 'P3D', 'e' => 'P1D']);

        $this->createPruner()->pruneEntity(Post::class, new RetentionPolicy(maxEntries: 2), null);

        $this->assertSame(['d', 'e'], $this->remainingEntries(Post::class));
    }

    public function testMaxEntriesWithoutExcessEntriesDeletesNothing(): void
    {
        $this->insertEntries(Post::class, ['a' => 'P5D', 'b' => 'P4D']);

        $this->assertSame([], $this->createPruner()->pruneEntity(Post::class, new RetentionPolicy(maxEntries: 2), null));
        $this->assertSame(['a', 'b'], $this->remainingEntries(Post::class));
    }

    public function testMaxEntriesAppliesOnTopOfTheDefaultCutoff(): void
    {
        $this->insertEntries(Post::class, ['a' => 'P2Y', 'b' => 'P5D', 'c' => 'P4D', 'd' => 'P3D']);

        $pruner = $this->createPruner();
        $pruner->pruneEntity(Post::class, new RetentionPolicy(maxEntries: 2), $pruner->now()->sub(new \DateInterval('P1Y')));

        $this->assertSame(['c', 'd'], $this->remainingEntries(Post::class));
    }

    public function testMaxAgeAndMaxEntriesAreCombined(): void
    {
        $this->insertEntries(Post::class, ['a' => 'P20D', 'b' => 'P5D', 'c' => 'P4D', 'd' => 'P3D']);

        // "a" is too old, "b" is beyond the 2 most recent entries
        $this->createPruner()->pruneEntity(Post::class, new RetentionPolicy('P10D', 2), null);

        $this->assertSame(['c', 'd'], $this->remainingEntries(Post::class));
    }

    public function testPoliciesOnlyAffectTheirOwnModel(): void
    {
        $this->insertEntries(Post::class, ['post-old' => 'P2Y', 'post-recent' => 'PT1M']);
        $this->insertEntries(Author::class, ['author-old' => 'P2Y', 'author-recent' => 'PT1M']);

        $this->createPruner()->pruneEntity(Post::class, new RetentionPolicy('P1Y', 1), null);

        $this->assertSame(['post-recent'], $this->remainingEntries(Post::class));
        $this->assertSame(['author-old', 'author-recent'], $this->remainingEntries(Author::class));
    }

    public function testTheRootIndexRowsOfTheDeletedEntriesAreDeleted(): void
    {
        $this->setEntityOptions([Comment::class => ['roots' => ['post']]]);
        $storage = $this->provider->getStorageServiceForEntity(Comment::class);
        new SchemaManager($this->provider)->createRootIndexTable($storage);
        $this->insertEntries(Comment::class, ['old' => 'P2Y', 'recent' => 'PT1M'], indexed: true);
        // the rows of another audit table stay
        $this->indexRow('posts_audit', 'old');
        // a row of a kept object, in a transaction whose entry is gone
        $this->indexRow('comments_audit', 'recent', 'tx-gone');

        $statements = $this->createPruner()->pruneEntity(Comment::class, new RetentionPolicy('P1Y'), null);

        $this->assertCount(2, $statements);
        $this->assertSame(['comments_audit recent tx-recent', 'posts_audit old tx-old'], $this->indexRows());
    }

    public function testTheRootIndexIsLeftAloneWithoutDeletion(): void
    {
        $this->setEntityOptions([Comment::class => ['roots' => ['post']]]);
        new SchemaManager($this->provider)->createRootIndexTable($this->provider->getStorageServiceForEntity(Comment::class));
        $this->insertEntries(Comment::class, ['recent' => 'PT1M'], indexed: true);
        // an orphan row, left alone
        $this->indexRow('comments_audit', 'gone');

        $this->assertSame([], $this->createPruner()->pruneEntity(Comment::class, new RetentionPolicy(maxEntries: 5), null));
        $this->assertSame(['comments_audit gone tx-gone', 'comments_audit recent tx-recent'], $this->indexRows());
    }

    public function testTheRootIndexIsNotReadWithoutItsTable(): void
    {
        $this->setEntityOptions([Comment::class => ['roots' => ['post']]]);
        $this->insertEntries(Comment::class, ['old' => 'P2Y']);

        $this->assertCount(1, $this->createPruner()->pruneEntity(Comment::class, new RetentionPolicy('P1Y'), null));
    }

    public function testTheRootIndexIsNotReadWithoutRoots(): void
    {
        $this->insertEntries(Comment::class, ['old' => 'P2Y']);

        // no root index table: no statement on it
        $this->assertCount(1, $this->createPruner()->pruneEntity(Comment::class, new RetentionPolicy('P1Y'), null));
        $this->assertSame([], $this->remainingEntries(Comment::class));
    }

    public function testDryRunDeletesNothingButReturnsTheStatements(): void
    {
        $this->insertEntries(Post::class, ['a' => 'P2Y', 'b' => 'P5D', 'c' => 'P4D']);

        $statements = $this->createPruner()->pruneEntity(Post::class, new RetentionPolicy('P1Y', 1), null, true);

        $this->assertCount(2, $statements);
        $this->assertMatchesRegularExpression('/^delete from .posts_audit. where .created_at. < \'\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\'$/', $statements[0]);
        $this->assertMatchesRegularExpression('/^delete from .posts_audit. where \(.created_at. < \'[^\']+\' or \(.created_at. = \'[^\']+\' and .id. <= \d+\)\)$/', $statements[1]);
        $this->assertSame(['a', 'b', 'c'], $this->remainingEntries(Post::class));
    }

    public function testAModelWithoutAuditTable(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->createPruner()->pruneEntity(\stdClass::class, null, null);
    }

    public function testGetAuditableEntities(): void
    {
        $this->assertSame([Author::class, Post::class, Comment::class, Tag::class], $this->createPruner()->getAuditableEntities());

        $provider = $this->createEloquentProvider(new Configuration([
            'skip_disabled_entities' => true,
            'entities' => [Author::class => [], Post::class => ['enabled' => false]],
        ]));
        $this->assertSame([Author::class], new RetentionPruner($provider)->getAuditableEntities());
    }

    public function testGetPoliciesSkipsModelsWithoutPolicy(): void
    {
        $this->setEntityOptions([
            Post::class => ['max_age' => 'P1Y', 'max_entries' => 10],
            Author::class => ['max_age' => null, 'max_entries' => null],
        ]);

        $policies = $this->createPruner()->getPolicies([Post::class, Author::class, Tag::class]);

        $this->assertSame([Post::class], array_keys($policies));
        $this->assertSame('P1Y', $policies[Post::class]->maxAge);
        $this->assertSame(10, $policies[Post::class]->maxEntries);
    }

    public function testGetPoliciesReportsEveryInvalidPolicy(): void
    {
        $this->setEntityOptions([
            Post::class => ['max_age' => 'P0D'],
            Author::class => ['max_entries' => 0],
            Comment::class => ['max_age' => 30],
            Tag::class => ['max_entries' => '10'],
        ]);

        try {
            $this->createPruner()->getPolicies([Post::class, Author::class, Comment::class, Tag::class]);
            $this->fail('An exception should have been thrown.');
        } catch (InvalidArgumentException $invalidArgumentException) {
            $message = $invalidArgumentException->getMessage();
            $this->assertStringContainsString(\sprintf('Model "%s": Invalid retention "maxAge" value "P0D"', Post::class), $message);
            $this->assertStringContainsString(\sprintf('Model "%s": Invalid retention "maxEntries" value 0', Author::class), $message);
            $this->assertStringContainsString(\sprintf('Model "%s": "max_age" must be a string, int given.', Comment::class), $message);
            $this->assertStringContainsString(\sprintf('Model "%s": "max_entries" must be an integer, string given.', Tag::class), $message);
        }
    }

    /**
     * No blog entries: the tests insert their own.
     */
    private function setupEntities(): void {}

    /**
     * @param array<string, array<string, mixed>> $options
     */
    private function setEntityOptions(array $options): void
    {
        $entities = [];
        foreach ([Author::class, Post::class, Comment::class, Tag::class] as $entity) {
            $entities[$entity] = ($options[$entity] ?? []) + ['enabled' => true];
        }

        $this->provider->getConfiguration()->setEntities($entities);
    }

    private function createPruner(): RetentionPruner
    {
        return new RetentionPruner($this->provider);
    }

    /**
     * Inserts audit entries, in the given order, created the given ISO 8601 duration ago.
     *
     * @param array<string, string> $entries object_id => age
     */
    private function insertEntries(string $entity, array $entries, bool $indexed = false): void
    {
        $table = new SchemaManager($this->provider)->getAuditTableName($entity);
        $pruner = $this->createPruner();
        // truncated to the second so that entries of the same age share the exact same creation date
        $now = new \DateTimeImmutable($pruner->now()->format('Y-m-d H:i:s'), $pruner->getTimezone());

        foreach ($entries as $objectId => $age) {
            Manager::table($table)->insert([
                'schema_version' => 2,
                'type' => 'update',
                'object_id' => $objectId,
                'transaction_id' => 'tx-'.$objectId,
                'diffs' => '{}',
                'created_at' => $now->sub(new \DateInterval($age))->format('Y-m-d H:i:s'),
            ]);

            if ($indexed) {
                $this->indexRow($table, $objectId);
            }
        }
    }

    private function indexRow(string $auditTable, string $objectId, ?string $transactionId = null): void
    {
        Manager::table($this->provider->getConfiguration()->getRootIndexTableName())->insert([
            'root_class' => Post::class,
            'root_id' => '1',
            'root_path' => 'post',
            'audit_table' => $auditTable,
            'object_id' => $objectId,
            'transaction_id' => $transactionId ?? 'tx-'.$objectId,
            'created_at' => '2026-01-01 00:00:00',
        ]);
    }

    /**
     * @return list<string> audit table, object id and transaction id of the rows of the root index, sorted
     */
    private function indexRows(): array
    {
        $rows = \array_map(
            static fn (object $row): string => $row->audit_table.' '.$row->object_id.' '.mb_rtrim($row->transaction_id),
            Manager::table($this->provider->getConfiguration()->getRootIndexTableName())->get(['audit_table', 'object_id', 'transaction_id'])->all(),
        );
        sort($rows);

        return $rows;
    }

    /**
     * @return list<string> object ids of the remaining entries, in insertion order
     */
    private function remainingEntries(string $entity): array
    {
        $table = new SchemaManager($this->provider)->getAuditTableName($entity);

        return \array_map(\strval(...), Manager::table($table)->orderBy('id')->pluck('object_id')->all());
    }
}
