<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Eloquent\Tests\Persistence\Reader\Filter;

use DH\Auditor\Exception\InvalidArgumentException;
use DH\Auditor\Model\Entry;
use DH\Auditor\Provider\Eloquent\Persistence\Reader\Filter\ChangedFieldFilter;
use DH\Auditor\Provider\Eloquent\Persistence\Reader\Query;
use DH\Auditor\Provider\Eloquent\Persistence\Reader\Reader;
use DH\Auditor\Provider\Eloquent\Tests\Fixtures\Model\Author;
use DH\Auditor\Provider\Eloquent\Tests\Fixtures\Model\Post;
use DH\Auditor\Provider\Eloquent\Tests\Fixtures\Model\Tag;
use DH\Auditor\Provider\Eloquent\Tests\Traits\Schema\BlogSchemaSetupTrait;
use Illuminate\Database\Capsule\Manager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[Small]
final class ChangedFieldFilterTest extends TestCase
{
    use BlogSchemaSetupTrait;

    public function testGetName(): void
    {
        $filter = new ChangedFieldFilter('title');

        $this->assertSame(Query::DIFFS, $filter->getName());
        $this->assertSame('title', $filter->getField());
    }

    public function testSeveralFields(): void
    {
        $filter = new ChangedFieldFilter(['title', 'body', 'title']);

        $this->assertSame(['title', 'body'], $filter->getFields());
    }

    #[DataProvider('provideRejectsInvalidFieldNamesCases')]
    public function testRejectsInvalidFieldNames(string $field): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid field name');

        new ChangedFieldFilter($field);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideRejectsInvalidFieldNamesCases(): iterable
    {
        yield 'empty' => [''];

        yield 'quote' => ["title' OR 1=1 --"];

        yield 'double quote' => ['title"'];

        yield 'json path' => ['$.title'];

        yield 'wildcard' => ['*'];

        yield 'leading digit' => ['1title'];

        yield 'trailing dot' => ['address.'];

        yield 'space' => ['created at'];
    }

    public function testAtLeastOneField(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new ChangedFieldFilter([]);
    }

    public function testGetSqlNeedsTheQuery(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new ChangedFieldFilter('title')->getSQL();
    }

    /**
     * The SQL predicate must select exactly the entries whose decoded diffs touch the field.
     */
    public function testMatchesTheEntriesWhoseDiffsTouchTheField(): void
    {
        $reader = new Reader($this->provider);
        foreach ([Post::class, Author::class, Tag::class] as $entity) {
            $entries = $reader->createQuery($entity, ['page_size' => null])->execute();
            $this->assertNotEmpty($entries);
            foreach (['title', 'body', 'author_id', 'fullname', 'email', 'tags', 'posts', 'source', 'target', 'id', 'class'] as $field) {
                $this->assertSame(
                    $this->expectedIds($entries, $field),
                    $this->ids($reader->createQuery($entity, ['changed_field' => $field, 'page_size' => null])->execute()),
                    \sprintf('Entries of %s touching "%s"', $entity, $field),
                );
            }
        }
    }

    public function testMatchesEveryOperationType(): void
    {
        $reader = new Reader($this->provider);

        $this->assertSame(['insert'], $this->types($reader->createQuery(Post::class, ['changed_field' => 'title', 'page_size' => null])->execute()));
        $this->assertSame(['update'], $this->types($reader->createQuery(Post::class, ['changed_field' => 'author_id', 'page_size' => null])->execute()));
        $this->assertSame(['insert', 'update'], $this->types($reader->createQuery(Author::class, ['changed_field' => 'fullname', 'page_size' => null])->execute()));
        // the pivot entries are recorded on their relation (source.field)
        $this->assertSame(['associate', 'dissociate'], $this->types($reader->createQuery(Post::class, ['changed_field' => 'tags', 'page_size' => null])->execute()));
        $this->assertCount(0, $reader->createQuery(Post::class, ['changed_field' => 'source', 'page_size' => null])->execute(), 'Association envelope keys are not fields.');
    }

    public function testEntriesThatChangedAnyOfSeveralFields(): void
    {
        $reader = new Reader($this->provider);
        $entries = $reader->createQuery(Post::class, ['page_size' => null])->execute();

        $expected = array_values(array_unique([...$this->expectedIds($entries, 'author_id'), ...$this->expectedIds($entries, 'title')]));
        rsort($expected);
        $this->assertNotSame($expected, $this->expectedIds($entries, 'title'));
        $this->assertSame($expected, $this->ids($reader->createQuery(Post::class, ['changed_field' => ['author_id', 'title'], 'page_size' => null])->execute()));
    }

    public function testCombinesWithOtherFiltersAndPagination(): void
    {
        $reader = new Reader($this->provider);
        $all = $reader->createQuery(Post::class, ['changed_field' => ['title', 'author_id'], 'page_size' => null])->execute();
        $this->assertGreaterThan(3, \count($all));

        $query = $reader->createQuery(Post::class, ['changed_field' => ['title', 'author_id'], 'type' => 'update', 'page' => 1, 'page_size' => 1]);
        $this->assertSame(\count(array_filter($all, static fn (Entry $entry): bool => 'update' === $entry->type)), $query->count());
        $this->assertGreaterThan(1, $query->count());
        $this->assertCount(1, $query->execute());

        $query = $reader->createQuery(Post::class, ['changed_field' => ['title', 'author_id'], 'page' => 2, 'page_size' => 2]);
        $this->assertSame(\count($all), $query->count());
        $this->assertSame(\array_slice($this->ids($all), 2, 2), $this->ids($query->execute()));
    }

    /**
     * Legacy rows (schema_version = 1) are matched as well, without their identity keys being mistaken for fields.
     * Removes match only when recorded with a full snapshot, and dotted field names are matched whole.
     */
    public function testMatchesRowsOfEveryFormat(): void
    {
        $reader = new Reader($this->provider);
        $table = $reader->getEntityAuditTableName(Post::class);
        $insert = $this->insertRow($table, 1, 'insert', ['title' => ['new' => 'Legacy insert']]);
        $update = $this->insertRow($table, 1, 'update', [
            '@source' => ['id' => 1, 'class' => Post::class, 'label' => 'Legacy', 'table' => 'posts'],
            'title' => ['old' => 'Legacy insert', 'new' => 'Legacy update'],
        ]);
        $remove = $this->insertRow($table, 1, 'remove', ['class' => Post::class, 'id' => 1, 'label' => 'Legacy', 'table' => 'posts']);
        $associate = $this->insertRow($table, 1, 'associate', [
            'source' => ['id' => 1, 'class' => Post::class, 'label' => 'Legacy', 'table' => 'posts', 'field' => 'tags'],
            'target' => ['id' => 1, 'class' => Tag::class, 'label' => 'techno', 'table' => 'tags', 'field' => 'posts'],
            'is_owning_side' => true,
            'table' => 'post_tag',
        ]);
        $dotted = $this->insertRow($table, 2, 'update', [
            'source' => ['id' => 1, 'class' => Post::class, 'label' => 'Embedded', 'table' => 'posts'],
            'changes' => ['address.street' => ['old' => 'Old street', 'new' => 'New street']],
        ]);
        // a legacy field may be named like a key of the v2 envelope
        $legacyChangesField = $this->insertRow($table, 1, 'update', ['changes' => ['old' => 'a', 'new' => 'b']]);
        $source = ['id' => 1, 'class' => Post::class, 'label' => 'Removed', 'table' => 'posts'];
        $snapshotRemove = $this->insertRow($table, 2, 'remove', ['source' => $source, 'changes' => ['title' => ['old' => 'Removed', 'new' => null]]]);
        $bareRemove = $this->insertRow($table, 2, 'remove', ['source' => $source, 'changes' => []]);
        // a field named in the source of an entry that is not an association is not a change
        $fieldInSource = $this->insertRow($table, 2, 'update', ['source' => [...$source, 'field' => 'title'], 'changes' => ['body' => ['old' => 'a', 'new' => 'b']]]);
        // a legacy field with a dot in its name
        $legacyDotted = $this->insertRow($table, 1, 'update', ['address.city' => ['old' => 'Lyon', 'new' => 'Paris']]);

        $titleIds = $this->ids($reader->createQuery(Post::class, ['changed_field' => 'title', 'page_size' => null])->execute());
        $this->assertContains($insert, $titleIds);
        $this->assertContains($update, $titleIds);
        $this->assertContains($snapshotRemove, $titleIds);
        $this->assertNotContains($bareRemove, $titleIds);
        $this->assertNotContains($fieldInSource, $titleIds);
        $this->assertSame([$legacyDotted], $this->ids($reader->createQuery(Post::class, ['changed_field' => 'address.city', 'page_size' => null])->execute()));
        $this->assertContains($associate, $this->ids($reader->createQuery(Post::class, ['changed_field' => 'tags', 'page_size' => null])->execute()));
        foreach (['id', 'class', 'label', 'table'] as $field) {
            $this->assertNotContains($remove, $this->ids($reader->createQuery(Post::class, ['changed_field' => $field, 'page_size' => null])->execute()), $field);
        }

        $this->assertSame([$legacyChangesField], $this->ids($reader->createQuery(Post::class, ['changed_field' => 'changes', 'page_size' => null])->execute()));
        $this->assertCount(0, $reader->createQuery(Post::class, ['changed_field' => 'new', 'page_size' => null])->execute());
        $this->assertSame([$dotted], $this->ids($reader->createQuery(Post::class, ['changed_field' => 'address.street', 'page_size' => null])->execute()));
        $this->assertCount(0, $reader->createQuery(Post::class, ['changed_field' => 'address', 'page_size' => null])->execute());
    }

    /**
     * @param array<Entry> $entries
     *
     * @return list<int>
     */
    private function expectedIds(array $entries, string $field): array
    {
        $ids = [];
        foreach ($entries as $entry) {
            $diffs = $entry->getDiffs();
            $matches = \in_array($entry->type, ['associate', 'dissociate'], true)
                ? $field === ($diffs['source']['field'] ?? null)
                : \array_key_exists($field, $diffs);
            if ($matches) {
                $ids[] = (int) $entry->id;
            }
        }

        return $ids;
    }

    /**
     * @param array<Entry> $entries
     *
     * @return list<int>
     */
    private function ids(array $entries): array
    {
        return \array_map(static fn (Entry $entry): int => (int) $entry->id, $entries);
    }

    /**
     * @param array<Entry> $entries
     *
     * @return list<string>
     */
    private function types(array $entries): array
    {
        $types = array_values(array_unique(\array_map(static fn (Entry $entry): string => $entry->type, $entries)));
        sort($types);

        return $types;
    }

    /**
     * @param array<string, mixed> $diffs
     */
    private function insertRow(string $table, int $schemaVersion, string $type, array $diffs): int
    {
        return Manager::table($table)->insertGetId([
            'schema_version' => $schemaVersion,
            'type' => $type,
            'object_id' => '1',
            'diffs' => json_encode($diffs, JSON_THROW_ON_ERROR),
            // after the entries of the fixtures: the most recent entries come first
            'created_at' => '2030-01-01 00:00:00',
        ]);
    }
}
