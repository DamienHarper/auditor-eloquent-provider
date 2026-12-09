<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Eloquent\Tests\Persistence\Reader;

use DH\Auditor\History\BlameOrigin;
use DH\Auditor\History\ChangeKind;
use DH\Auditor\Model\Entry;
use DH\Auditor\Provider\Eloquent\Configuration;
use DH\Auditor\Provider\Eloquent\Persistence\Reader\Filter\BlameOriginFilter;
use DH\Auditor\Provider\Eloquent\Persistence\Reader\Filter\ChangedFieldFilter;
use DH\Auditor\Provider\Eloquent\Persistence\Reader\Filter\SimpleFilter;
use DH\Auditor\Provider\Eloquent\Persistence\Reader\Query;
use DH\Auditor\Provider\Eloquent\Persistence\Reader\Reader;
use DH\Auditor\Provider\Eloquent\Tests\Fixtures\Model\Comment;
use DH\Auditor\Provider\Eloquent\Tests\Fixtures\Model\Post;
use DH\Auditor\Provider\Eloquent\Tests\Traits\Schema\BlogSchemaSetupTrait;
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

    public function testFieldHistory(): void
    {
        $this->createPost();

        $entries = $this->reader()->getFieldHistory(Post::class, $this->post->id, 'title')->execute();
        $this->assertSame(['update', 'update', 'insert'], array_map(static fn (Entry $entry): string => $entry->type, $entries));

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
            array_map(static fn (Entry $entry): ?int => $entry->id, $entries),
            array_map(static fn (array $row): int => is_numeric($row['id']) ? (int) $row['id'] : 0, $rows),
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
        return array_values(array_unique(array_map(static fn (Entry $entry): string => $entry->type, $entries)));
    }
}
