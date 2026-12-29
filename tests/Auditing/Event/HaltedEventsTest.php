<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Eloquent\Tests\Auditing\Event;

use DH\Auditor\Provider\Eloquent\Configuration;
use DH\Auditor\Provider\Eloquent\Tests\Fixtures\Model\Author;
use DH\Auditor\Provider\Eloquent\Tests\Fixtures\Model\DatedPost;
use DH\Auditor\Provider\Eloquent\Tests\Fixtures\Model\Post;
use DH\Auditor\Provider\Eloquent\Tests\Traits\Schema\BlogSchemaSetupTrait;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Capsule\Manager;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;

/**
 * Laravel stops at the first listener that answers "creating", "updating" or "deleting", and the ones of the
 * application run first: an observer that returns true hides the event from the auditor.
 *
 * @internal
 */
#[Small]
final class HaltedEventsTest extends TestCase
{
    use BlogSchemaSetupTrait;

    public function testAChangeWhoseEventWasHaltedIsAudited(): void
    {
        $this->answer(['creating', 'updating', 'deleting'], Author::class);

        $author = new Author();
        $author->fullname = 'Halted';
        $author->email = 'halted@example.com';
        $author->save();
        $id = $author->id;
        $author->update(['fullname' => 'Updated']);
        $author->delete();

        $this->assertSame([
            ['insert', ['email' => ['new' => 'halted@example.com', 'old' => null], 'fullname' => ['new' => 'Halted', 'old' => null]]],
            ['update', ['fullname' => ['new' => 'Updated', 'old' => 'Halted']]],
            ['remove', []],
        ], $this->entries('authors_audit', $id));
    }

    public function testASoftDeleteWhoseEventWasHaltedIsRecordedAsSuch(): void
    {
        $this->answer(['deleting'], Post::class);

        $post = Post::query()->findOrFail(1);
        $post->delete();
        $post->forceDelete();

        $extraData = Manager::table('posts_audit')->where('object_id', '1')->where('type', 'remove')->orderBy('id')->pluck('extra_data')->all();
        $this->assertCount(2, $extraData);
        $this->assertSame(['soft_delete' => true], json_decode((string) $extraData[0], true));
        $this->assertNull($extraData[1]);
    }

    public function testTheSnapshotOfARemovalWhoseEventWasHaltedIsRecorded(): void
    {
        $this->provider = $this->createEloquentProvider(new Configuration(['full_snapshot_on_remove' => true, 'entities' => [Author::class => ['roots' => []]]]));
        $this->answer(['deleting'], Author::class);

        Author::query()->findOrFail(2)->delete();

        $this->assertContains(
            ['remove', ['email' => ['new' => null, 'old' => 'chuck.norris@gmail.com'], 'fullname' => ['new' => null, 'old' => 'Chuck Norris']]],
            $this->entries('authors_audit', 2),
        );
    }

    public function testTheUpdateDateSetByLaravelIsLeftOut(): void
    {
        $this->datedPosts(['ignored_columns' => ['body']]);
        $this->answer(['updating'], DatedPost::class);

        $post = DatedPost::query()->findOrFail(1);
        $title = $post->title;
        $before = \count($this->entries('posts_audit', 1));
        $post->update(['body' => 'ignored']);
        $post->update(['title' => 'Changed']);
        Carbon::setTestNow('2030-01-01 00:00:00');

        try {
            $post->touch();
        } finally {
            Carbon::setTestNow();
        }

        $entries = \array_slice($this->entries('posts_audit', 1), $before);
        $this->assertCount(2, $entries);
        $this->assertSame(['title' => ['new' => 'Changed', 'old' => $title]], $entries[0][1]);
        $this->assertSame(['updated_at'], array_keys((array) $entries[1][1]));
    }

    /**
     * The dates it replaces are lost by the time the auditor hears of the removal.
     */
    public function testTheSnapshotOfASoftDeleteWhoseEventWasHaltedLeavesTheNewDatesOut(): void
    {
        $this->datedPosts([], ['full_snapshot_on_remove' => true]);
        $this->answer(['deleting'], DatedPost::class);

        DatedPost::query()->findOrFail(1)->delete();

        $entries = $this->entries('posts_audit', 1);
        $changes = (array) $entries[\count($entries) - 1][1];
        $this->assertArrayHasKey('title', $changes);
        $this->assertArrayNotHasKey('deleted_at', $changes);
        $this->assertArrayNotHasKey('updated_at', $changes);
    }

    /**
     * @param array<string, mixed> $options       options of the model
     * @param array<string, mixed> $configuration options of the provider
     */
    private function datedPosts(array $options, array $configuration = []): void
    {
        Manager::schema()->table('posts', static fn (Blueprint $table) => $table->dateTime('updated_at')->nullable());
        $this->provider = $this->createEloquentProvider(new Configuration([...$configuration, 'entities' => [DatedPost::class => $options]]));
    }

    /**
     * @param list<string>        $events
     * @param class-string<Model> $model
     */
    private function answer(array $events, string $model): void
    {
        $dispatcher = Model::getEventDispatcher();
        $this->assertInstanceOf(Dispatcher::class, $dispatcher);
        foreach ($events as $event) {
            $dispatcher->listen(\sprintf('eloquent.%s: %s', $event, $model), static fn (): bool => true);
        }
    }

    /**
     * @return list<array{string, null|array<string, mixed>}> type and changes of the entries
     */
    private function entries(string $table, int $id): array
    {
        $entries = [];
        foreach (Manager::table($table)->where('object_id', (string) $id)->orderBy('id')->get() as $row) {
            $row = (array) $row;
            $changes = json_decode((string) $row['diffs'], true, 512, JSON_THROW_ON_ERROR)['changes'] ?? null;
            if (\is_array($changes)) {
                ksort($changes);
                array_walk($changes, static fn (array &$change): bool => ksort($change));
            }

            $entries[] = [$row['type'], $changes];
        }

        return $entries;
    }
}
