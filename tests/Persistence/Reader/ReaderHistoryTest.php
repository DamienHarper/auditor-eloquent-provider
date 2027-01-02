<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Eloquent\Tests\Persistence\Reader;

use DH\Auditor\Exception\InvalidArgumentException;
use DH\Auditor\History\BlameOrigin;
use DH\Auditor\History\ChangeKind;
use DH\Auditor\Model\Entry;
use DH\Auditor\Provider\Eloquent\Configuration;
use DH\Auditor\Provider\Eloquent\Persistence\Reader\Filter\BlameOriginFilter;
use DH\Auditor\Provider\Eloquent\Persistence\Reader\Filter\ChangedFieldFilter;
use DH\Auditor\Provider\Eloquent\Persistence\Reader\Filter\FilterInterface;
use DH\Auditor\Provider\Eloquent\Persistence\Reader\Filter\SimpleFilter;
use DH\Auditor\Provider\Eloquent\Persistence\Reader\Query;
use DH\Auditor\Provider\Eloquent\Persistence\Reader\Reader;
use DH\Auditor\Provider\Eloquent\Tests\Fixtures\Model\Comment;
use DH\Auditor\Provider\Eloquent\Tests\Fixtures\Model\Post;
use DH\Auditor\Provider\Eloquent\Tests\Traits\Schema\BlogSchemaSetupTrait;
use Illuminate\Database\Capsule\Manager;
use Illuminate\Database\Schema\Blueprint;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;
use Symfony\Component\OptionsResolver\Exception\InvalidOptionsException;

/**
 * Field-level reads (getLastChanges(), getFieldHistory()), the changed_field and blame_origin options, the read
 * scope and Query::iterate().
 *
 * @internal
 */
#[Small]
final class ReaderHistoryTest extends TestCase
{
    use BlogSchemaSetupTrait;

    private Post $post;

    public function testLastChanges(): void
    {
        $this->createPost();

        $changes = $this->reader()->getLastChanges(Post::class, $this->post->id, ['title', 'body']);

        $this->assertSame(ChangeKind::Changed, $changes['title']?->kind);
        $this->assertSame('Hello', $changes['title']->old);
        $this->assertSame('Hello world', $changes['title']->new);
        $this->assertSame('Hello world', $changes['title']->getValue('title'));
        $this->assertSame(ChangeKind::Created, $changes['body']?->kind, 'A field never changed comes with the creation of the model.');
        $this->assertSame('Body', $changes['body']->getValue('body'));
        $this->assertSame([], $this->reader()->getLastChanges(Post::class, $this->post->id, []));
        $this->assertSame(['title' => null], $this->reader()->getLastChanges(Post::class, 999, ['title']));
    }

    public function testLastChangesTakeTheOptionsOfCreateQuery(): void
    {
        $this->createPost();

        $changes = $this->reader()->getLastChanges(Post::class, $this->post->id, ['title'], ['type' => 'insert']);

        $this->assertSame(ChangeKind::Created, $changes['title']?->kind);
        $this->assertSame('Hi', $changes['title']->getValue('title'));
    }

    public function testTheCreationOfAFieldNeverChangedTakesTheOptionsToo(): void
    {
        $this->createPost();

        $changes = $this->reader()->getLastChanges(Post::class, $this->post->id, ['title', 'body'], ['blame_origin' => 'console']);

        $this->assertSame(['title' => null, 'body' => null], $changes, 'The post was created in a web request.');
    }

    public function testLastChangesCheckTheFieldNamesWhateverTheTable(): void
    {
        $this->createPost();
        $table = $this->reader()->createQuery(Post::class)->getTable();
        Manager::schema()->table($table, static function (Blueprint $table): void {
            $table->dropColumn('schema_version');
        });

        Manager::table($table)->insert([
            'type' => 'update',
            'object_id' => (string) $this->post->id,
            'diffs' => json_encode(['title' => ['old' => 'Hello world', 'new' => 'Legacy']], JSON_THROW_ON_ERROR),
            'created_at' => '2030-01-01 00:00:00',
        ]);

        $changes = $this->reader()->getLastChanges(Post::class, $this->post->id, ['title']);
        $this->assertSame('Legacy', $changes['title']?->getValue('title'), 'A legacy table not upgraded yet is scanned.');

        $this->expectException(InvalidArgumentException::class);
        $this->reader()->getLastChanges(Post::class, $this->post->id, ['e-mail']);
    }

    public function testFieldHistory(): void
    {
        $this->createPost();

        $entries = $this->reader()->getFieldHistory(Post::class, $this->post->id, 'title')->execute();
        $this->assertSame(['update', 'update', 'insert'], \array_map(static fn (Entry $entry): string => $entry->type, $entries));

        $all = $this->reader()->getFieldHistory(Post::class, null, 'title')->execute();
        $this->assertGreaterThan(\count($entries), \count($all), 'All the posts of a class.');
        $this->assertSame([], array_filter($all, static fn (Entry $entry): bool => !\array_key_exists('title', $entry->getDiffs())));
    }

    public function testChangedFieldAndBlameOriginOptions(): void
    {
        $query = $this->reader()->createQuery(Post::class, ['changed_field' => ['title', 'body'], 'blame_origin' => 'http']);

        $changed = $query->getFilters()[Query::DIFFS][0] ?? null;
        $this->assertInstanceOf(ChangedFieldFilter::class, $changed);
        $this->assertSame(['title', 'body'], $changed->getFields());
        $origin = $query->getFilters()[Query::BLAME][0] ?? null;
        $this->assertInstanceOf(BlameOriginFilter::class, $origin);
        $this->assertSame([BlameOrigin::Http], $origin->getOrigins());

        $query = $this->reader()->createQuery(Post::class, ['changed_field' => [], 'blame_origin' => []]);
        $this->assertSame([], $query->getFilters()[Query::DIFFS]);
        $this->assertSame([], $query->getFilters()[Query::BLAME]);
    }

    public function testInvalidChangedFieldOption(): void
    {
        $this->expectException(InvalidOptionsException::class);

        $this->reader()->createQuery(Post::class, ['changed_field' => 42]);
    }

    public function testReadScopeAppliesToEveryQuery(): void
    {
        $this->createPost();
        $seen = [];
        $this->configuration()->setReadScope(static function (Query $query, string $entity) use (&$seen): void {
            $seen[$entity] = true;
            $query->addFilter(new SimpleFilter(Query::TYPE, 'insert'));
        });
        $reader = $this->reader();

        $this->assertSame(['insert'], $this->types($reader->createQuery(Post::class, ['page_size' => null])->execute()));

        $changes = $reader->getLastChanges(Post::class, $this->post->id, ['title']);
        $this->assertSame(ChangeKind::Created, $changes['title']?->kind, 'The updates of the title are out of the scope.');
        $this->assertSame('Hi', $changes['title']->getValue('title'));

        $transactionId = $reader->createQuery(Comment::class, ['page_size' => 1])->execute()[0]->transactionId;
        $this->assertIsString($transactionId);
        foreach ($reader->getAuditsByTransactionId($transactionId) as $entries) {
            $this->assertSame(['insert'], $this->types($entries));
        }

        $this->assertArrayHasKey(Post::class, $seen);
        $this->assertArrayHasKey(Comment::class, $seen);
    }

    public function testTheReadScopeOnlyRestricts(): void
    {
        $this->createPost();
        $other = Post::create(['title' => 'Other', 'body' => 'Body']);
        $this->configuration()->setReadScope(function (Query $query): void {
            $query->addFilter(new SimpleFilter(Query::OBJECT_ID, (string) $this->post->id));
        });
        $reader = $this->reader();

        $this->assertSame([], $reader->createQuery(Post::class, ['object_id' => (string) $other->id])->execute(), 'A filter on the column of the scope does not widen it.');
        $this->assertSame([], $reader->createQuery(Post::class, ['object_id' => (string) $other->id])->resetQueryPart('filters')->addFilter(new SimpleFilter(Query::OBJECT_ID, (string) $other->id))->execute(), 'Resetting the filters keeps the scope.');
        $this->assertSame([(string) $this->post->id], array_values(array_unique(\array_map(static fn (Entry $entry): string => $entry->objectId, $reader->createQuery(Post::class, ['page_size' => null])->resetQueryPart('filters')->execute()))));
        $this->assertSame([], $reader->createQuery(Post::class)->getFilters()[Query::OBJECT_ID], 'The filters of the scope are kept apart.');

        $transactionIds = \array_map(static fn (Entry $entry): ?string => $entry->transactionId, $reader->createQuery(Post::class, ['page_size' => null])->execute());
        $this->assertCount(3, $transactionIds);
        $first = $reader->createQuery(Post::class, ['transaction_id' => $transactionIds[0]]);
        $this->assertSame([], $first->transactionEntries([$transactionIds[1]]), 'The entries of transactions keep the filter of the query on the transaction column.');
        $this->assertCount(1, $first->transactionEntries([$transactionIds[0], $transactionIds[1]]));
    }

    public function testAReadScopeThatResetsTheFiltersIsKept(): void
    {
        $this->createPost();
        $other = Post::create(['title' => 'Other', 'body' => 'Body']);
        // the filters the scope drops are freed: the one it adds may take the object id of one of them
        $this->configuration()->setReadScope(function (Query $query): void {
            $query->resetQueryPart('filters');
            $query->addFilter(new SimpleFilter(Query::OBJECT_ID, (string) $this->post->id));
        });

        $query = $this->reader()->createQuery(Post::class, ['type' => 'insert', 'object_id' => (string) $other->id]);

        $this->assertSame([], array_filter($query->getFilters()), 'The filters of the scope are not filters of the query.');
        $this->assertSame([(string) $this->post->id], array_values(array_unique(\array_map(static fn (Entry $entry): string => $entry->objectId, $query->resetQueryPart('filters')->execute()))));
    }

    public function testTheReadScopeSeesTheFiltersOfTheQuery(): void
    {
        $this->createPost();
        $seen = [];
        $this->configuration()->setReadScope(static function (Query $query) use (&$seen): void {
            $seen[] = \array_map(static fn (FilterInterface $filter): mixed => $filter->getValue(), $query->getFilters()[Query::OBJECT_ID]);
            if ([] === $query->getFilters()[Query::OBJECT_ID]) {
                $query->addFilter(new SimpleFilter(Query::TYPE, 'insert'));
            }
        });

        $this->assertSame(['update', 'insert'], $this->types($this->reader()->createQuery(Post::class, ['object_id' => (string) $this->post->id])->execute()));
        $this->assertSame(['insert'], $this->types($this->reader()->createQuery(Post::class, ['page_size' => null])->execute()));
        $this->assertSame([[(string) $this->post->id], []], $seen);
    }

    public function testTheReadScopeOption(): void
    {
        $scope = static function (Query $query, string $entity): void {};

        $this->assertNull(new Configuration([])->getReadScope());
        $this->assertSame($scope, new Configuration(['read_scope' => $scope])->getReadScope());
        $this->assertNull(new Configuration(['read_scope' => $scope])->setReadScope(null)->getReadScope());
    }

    public function testIterateYieldsTheRawRowsOfExecute(): void
    {
        $query = $this->reader()->createQuery(Post::class, ['page_size' => null]);
        $entries = $query->execute();
        $rows = iterator_to_array($query->iterate(), false);

        $this->assertNotEmpty($entries);
        $this->assertSame(
            \array_map(static fn (Entry $entry): ?int => $entry->id, $entries),
            \array_map(static fn (array $row): int => is_numeric($row['id']) ? (int) $row['id'] : 0, $rows),
        );
        $this->assertIsString($rows[0]['created_at'], 'The raw value of created_at.');
        $this->assertArrayNotHasKey('entity', $rows[0]);

        $query->addFilter(new SimpleFilter(Query::OBJECT_ID, 'none'));
        $this->assertSame([], iterator_to_array($query->iterate(), false));
    }

    /**
     * A post created as "Hi", then renamed twice in other transactions.
     */
    private function createPost(): void
    {
        $this->post = Post::create(['title' => 'Hi', 'body' => 'Body']);
        $this->post->title = 'Hello';
        $this->post->save();
        $this->post->title = 'Hello world';
        $this->post->save();
    }

    private function reader(): Reader
    {
        return new Reader($this->provider);
    }

    private function configuration(): Configuration
    {
        $configuration = $this->provider->getConfiguration();
        $this->assertInstanceOf(Configuration::class, $configuration);

        return $configuration;
    }

    /**
     * @param array<Entry> $entries
     *
     * @return list<string>
     */
    private function types(array $entries): array
    {
        return array_values(array_unique(\array_map(static fn (Entry $entry): string => $entry->type, $entries)));
    }
}
