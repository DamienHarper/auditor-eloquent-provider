<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Eloquent\Tests\Persistence\Revert;

use DH\Auditor\Blame\BlameContext;
use DH\Auditor\Exception\InvalidArgumentException;
use DH\Auditor\Exception\RevertException;
use DH\Auditor\Masking\MaskStrategy;
use DH\Auditor\Model\Entry;
use DH\Auditor\Provider\Eloquent\Persistence\Reader\Reader;
use DH\Auditor\Provider\Eloquent\Persistence\Revert\Reverter;
use DH\Auditor\Provider\Eloquent\Tests\Fixtures\Resolver\CategoryLabelResolver;
use DH\Auditor\Provider\Eloquent\Tests\Fixtures\Revert\CastLabel;
use DH\Auditor\Provider\Eloquent\Tests\Fixtures\Revert\Customer;
use DH\Auditor\Provider\Eloquent\Tests\Fixtures\Revert\Invoice;
use DH\Auditor\Provider\Eloquent\Tests\Fixtures\Revert\InvoiceLabel;
use DH\Auditor\Provider\Eloquent\Tests\Fixtures\Revert\Label;
use DH\Auditor\Provider\Eloquent\Tests\Fixtures\Revert\Level;
use DH\Auditor\Provider\Eloquent\Tests\Fixtures\Revert\Line;
use DH\Auditor\Provider\Eloquent\Tests\Fixtures\Revert\TextEncrypter;
use DH\Auditor\Provider\Eloquent\Tests\Fixtures\StatementLog;
use DH\Auditor\Provider\Eloquent\Tests\Traits\Schema\SchemaSetupTrait;
use DH\Auditor\Revert\ConflictStrategy;
use DH\Auditor\Revert\Obstacle;
use DH\Auditor\Revert\ObstacleKind;
use DH\Auditor\Revert\RevertOperation;
use DH\Auditor\Revert\RevertPlan;
use DH\Auditor\User\User;
use Illuminate\Database\Capsule\Manager;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Schema\Blueprint;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[Small]
final class ReverterTest extends TestCase
{
    use SchemaSetupTrait;

    public function testAnUpdateOfEveryColumnIsUndoneAndAudited(): void
    {
        $customer = $this->customer();
        $before = $this->row($customer);
        $transaction = $this->transaction(static fn () => $customer->update([
            'name' => 'Bob', 'level' => Level::Silver, 'balance' => '3.10', 'active' => false, 'born_on' => null,
            'settings' => ['color' => 'blue', 'new' => ['a' => 1]], 'code' => null, 'seen_at' => null,
        ]));
        $this->provider->getAuditor()->getConfiguration()->setUserProvider(static fn (): User => new User('7', 'julie'));

        $plan = $this->reverter()->plan($transaction);
        $this->assertSame([['update', 'Customer', ['name', 'level', 'balance', 'active', 'born_on', 'settings', 'code', 'seen_at']]], $this->summary($plan));
        $this->assertSame('Bob', $customer->fresh()->name, 'A plan writes nothing.');

        $this->reverter()->revert($transaction);

        $this->assertSame($before, array_replace($this->row($customer), ['updated_at' => $before['updated_at']]));
        $this->assertSame(['color' => 'red', 'sizes' => [1, 2]], $customer->fresh()->settings);
        $entry = $this->lastEntry(Customer::class);
        $this->assertSame('update', $entry->type);
        $this->assertSame('julie', $entry->username);
        $this->assertSame(['revert', $transaction, ['transactions' => [$transaction]]], [$entry->via['type'] ?? null, $entry->via['label'] ?? null, $entry->via['data'] ?? null]);
        $this->assertInstanceOf(Entry::class, $entry);
        $this->assertSame('Bob', $entry->getDiffs()['name']['old']);
        $this->assertTrue($this->provider->getAuditor()->getConfiguration()->getBlameContextStack()->isEmpty());

        $this->assertTrue($this->reverter()->revert($transaction)->isEmpty());

        // a revert is an action like another
        $this->reverter()->revert((string) $entry->transactionId);
        $this->assertSame('Bob', $customer->fresh()->name);
    }

    public function testAConflictWritesNothing(): void
    {
        $customer = $this->customer();
        $transaction = $this->transaction(static fn () => $customer->update(['name' => 'Bob', 'balance' => '1.00', 'updated_at' => '2020-01-01 00:00:00']));
        $this->transaction(static fn () => $customer->update(['name' => 'Carl', 'updated_at' => '2021-01-01 00:00:00']));

        try {
            $this->reverter()->revert($transaction);
            $this->fail('The customer was renamed since.');
        } catch (RevertException $exception) {
            $this->assertSame([['conflict', 'name']], $this->obstacles($exception->plan));
        }

        $this->assertSame('1.00', $customer->fresh()->balance);

        $this->reverter()->revert($transaction, ConflictStrategy::Skip);
        $this->assertSame(['Carl', '12.50'], [$customer->fresh()->name, $customer->fresh()->balance]);

        $this->reverter()->revert($transaction, ConflictStrategy::Overwrite);
        $this->assertSame('Ann', $customer->fresh()->name);
    }

    /**
     * A customer deleted with their invoices, one of which corrects another.
     */
    #[TestWith([true])]
    #[TestWith([false])]
    public function testModelsDeletedTogetherComeBackWithTheirKeys(bool $snapshot): void
    {
        $customer = $this->customer();
        $first = Invoice::create(['customer_id' => $customer->id, 'number' => 'F1']);
        $second = Invoice::create(['customer_id' => $customer->id, 'number' => 'F2', 'corrects_id' => $first->id]);
        $label = Label::create(['name' => 'late']);
        $first->labels()->attach($label->id, ['position' => 3]);
        $before = $this->row($customer);
        $transaction = $this->transaction(static function () use ($customer, $first, $second, $label): void {
            $first->labels()->detach($label->id);
            $second->delete();
            $first->delete();
            $customer->delete();
        });
        $this->assertNull(Customer::find($customer->id));

        $plan = $this->reverter()->plan($transaction);
        $this->assertSame([['masked_value', 'secret']], $this->obstacles($plan));

        $plan = $this->reverter()->revert($transaction, ConflictStrategy::Skip);

        $this->assertSame(['Customer', 'Invoice', 'Invoice', 'Invoice'], array_column($this->summary($plan), 1));
        $this->assertSame(['create', 'create', 'create', 'link'], array_column($this->summary($plan), 0));
        $after = $this->row($customer);
        $this->assertSame(array_replace($before, ['secret' => null, 'note' => null]), $snapshot ? $after : array_replace($after, ['created_at' => $before['created_at'], 'updated_at' => $before['updated_at']]));
        $this->assertSame([$first->id, null], [Invoice::find($second->id)->corrects_id, Invoice::find($first->id)->corrects_id]);
        $this->assertSame([$label->id], Invoice::find($first->id)->labels()->pluck('labels.id')->all());
        $this->assertSame($snapshot ? ['secret', 'note', 'labels'] : ['secret', 'note', 'created_at', 'labels'], array_column($plan->notices, 'field'));

        $entry = $this->lastEntry(Customer::class);
        $this->assertSame(['insert', (string) $customer->id], [$entry->type, $entry->objectId]);
        $this->assertInstanceOf(Entry::class, $entry);
        $this->assertArrayNotHasKey('id', $entry->getDiffs(), 'A generated key is not a change.');

        // and once more: what was created again is deleted
        $this->reverter()->revert((string) $entry->transactionId);
        $this->assertNull(Customer::find($customer->id));
        $this->assertSame(0, Manager::table('invoice_label')->count());
    }

    public function testACreationIsUndone(): void
    {
        $customer = null;
        $transaction = $this->transaction(function () use (&$customer): void {
            $customer = $this->customer();
            $first = Invoice::create(['customer_id' => $customer->id, 'number' => 'F1']);
            $first->labels()->attach(Label::create(['name' => 'late']));
            Invoice::create(['customer_id' => $customer->id, 'number' => 'F2', 'corrects_id' => $first->id]);
        });

        $plan = $this->reverter()->revert($transaction);

        $this->assertSame([['unlink', 'Invoice'], ['delete', 'Invoice'], ['delete', 'Invoice'], ['delete', 'Customer']], array_values(array_filter(\array_map(static fn (array $operation): array => \array_slice($operation, 0, 2), $this->summary($plan)), static fn (array $operation): bool => 'Label' !== $operation[1])));
        $this->assertSame([0, 0, 0, 0], [Customer::count(), Invoice::count(), Manager::table('invoice_label')->count(), Label::count()]);
        $this->assertSame(1, Label::withTrashed()->count(), 'A model that can be soft deleted is.');
        $this->assertSame('dissociate', $this->lastEntry(Invoice::class, ['type' => 'dissociate'])->type);
    }

    public function testAModelThatARowRefersToIsNotDeleted(): void
    {
        $customer = null;
        $transaction = $this->transaction(function () use (&$customer): void {
            $customer = $this->customer();
        });
        $invoice = Invoice::create(['customer_id' => $customer->id, 'number' => 'F1']);

        $plan = $this->reverter()->plan($transaction, ConflictStrategy::Skip);
        $this->assertSame([ObstacleKind::Referenced], array_column($plan->obstacles, 'kind'));
        $this->assertStringContainsString('the table "invoices" (customer_id)', $plan->obstacles[0]->message);

        $invoice->update(['customer_id' => null]);
        $this->reverter()->revert($transaction);
        $this->assertNull($customer->fresh());
    }

    public function testAModelThatTheApplicationDeletesTooIsKept(): void
    {
        $customer = null;
        $transaction = $this->transaction(function () use (&$customer): void {
            $customer = $this->customer();
        });
        $other = $this->customer('Zoe');
        Customer::deleted(static function (Customer $deleted) use ($other): void {
            if (!$deleted->is($other)) {
                $other->fresh()?->delete();
            }
        });

        try {
            $this->reverter()->revert($transaction);
            $this->fail('Another customer would be deleted.');
        } catch (RevertException $exception) {
            $this->assertSame([ObstacleKind::Referenced], array_column($exception->plan->obstacles, 'kind'));
            $this->assertSame((string) $other->id, $exception->plan->obstacles[0]->object->id);
        }

        $this->assertSame(2, Customer::count());
    }

    public function testAMissingReferenceIsAnObstacle(): void
    {
        $customer = $this->customer();
        $invoice = Invoice::create(['customer_id' => $customer->id, 'number' => 'F1']);
        $transaction = $this->transaction(static fn () => $invoice->update(['customer_id' => null, 'number' => 'F2']));
        $customer->delete();

        $this->assertSame([['reference_missing', 'customer_id']], $this->obstacles($this->reverter()->plan($transaction)));

        $this->reverter()->revert($transaction, ConflictStrategy::Skip);
        $this->assertSame(['F1', null], [$invoice->fresh()->number, $invoice->fresh()->customer_id]);
    }

    public function testAReferenceToARowWithoutModel(): void
    {
        $currency = Manager::table('currencies')->insertGetId(['name' => 'EUR']);
        $invoice = Invoice::create(['number' => 'F1', 'currency_id' => $currency]);
        $transaction = $this->transaction(static fn () => $invoice->update(['currency_id' => null]));

        $this->reverter()->revert($transaction);
        $this->assertSame($currency, $invoice->fresh()->currency_id);

        $invoice->fresh()->update(['currency_id' => null]);
        Manager::table('currencies')->delete();
        $this->assertSame([['reference_missing', 'currency_id']], $this->obstacles($this->reverter()->plan($transaction)));
    }

    public function testLinksAreUndone(): void
    {
        $invoice = Invoice::create(['number' => 'F1']);
        [$late, $paid] = [Label::create(['name' => 'late']), Label::create(['name' => 'paid'])];
        $invoice->labels()->attach($late->id);
        $transaction = $this->transaction(static fn () => $invoice->labels()->sync([$paid->id]));

        $plan = $this->reverter()->revert($transaction);

        $this->assertSame(['unlink', 'link'], array_column($this->summary($plan), 0));
        $this->assertSame([$late->id], $invoice->labels()->pluck('labels.id')->all());
        $this->assertSame('revert', $this->lastEntry(Invoice::class)->via['type'] ?? null);
    }

    /**
     * Nothing tells which one of the rows of the join table the action wrote.
     */
    public function testAPairLinkedSeveralTimes(): void
    {
        $invoice = Invoice::create(['number' => 'F1']);
        $label = Label::create(['name' => 'late']);
        $invoice->labels()->attach($label->id, ['position' => 1]);
        $transaction = $this->transaction(static fn () => $invoice->labels()->attach($label->id, ['position' => 2]));

        $this->assertSame([['unsupported', 'labels']], $this->obstacles($this->reverter()->plan($transaction)));
        $this->reverter()->revert($transaction, ConflictStrategy::Skip);
        $this->assertSame([1, 2], $invoice->labels()->orderBy('position')->pluck('position')->map(\intval(...))->all());
    }

    /**
     * The entry of a creation leaves out the columns that are null.
     */
    #[TestWith([true])]
    #[TestWith([false])]
    public function testAnEmptyColumnDoesNotTakeTheDefaultValueOfItsModel(bool $snapshot): void
    {
        $line = Line::create(['price' => 5, 'currency' => null]);
        $kept = Line::create(['price' => 5]);
        $transaction = $this->transaction(static function () use ($line, $kept): void {
            $line->delete();
            $kept->delete();
        });

        $plan = $this->reverter()->revert($transaction);

        $this->assertNull(Line::findOrFail($line->id)->currency);
        $this->assertSame(['EUR', 'h'], [Line::findOrFail($kept->id)->currency, Line::findOrFail($kept->id)->unit]);
        $this->assertSame($snapshot ? [] : ['currency'], array_column($plan->notices, 'field'));
    }

    /**
     * Nothing tells that such a column was empty: it is left to its model.
     *
     * @param array<string, mixed> $options
     */
    #[TestWith([['ignored_columns' => ['currency']]])]
    #[TestWith([['masks' => ['currency' => MaskStrategy::Hidden]]])]
    public function testAColumnThatTheEntriesDoNotTellHasTheDefaultValueOfItsModel(array $options): void
    {
        $this->provider->getConfiguration()->setEntities([Line::class => ['enabled' => true] + $options]);
        $line = Line::create(['price' => 5]);
        $transaction = $this->transaction(static fn () => $line->delete());

        $plan = $this->reverter()->revert($transaction, ConflictStrategy::Skip);

        $this->assertSame('EUR', Line::findOrFail($line->id)->currency);
        $this->assertNotContains(ObstacleKind::UnknownState, array_column($plan->notices, 'kind'));
    }

    public function testAMaskedColumnWithADefaultValueInTheDatabaseIsToldOnce(): void
    {
        $this->provider->getConfiguration()->setEntities([Customer::class => ['enabled' => true, 'masks' => ['points' => MaskStrategy::Hidden]]]);
        $customer = $this->customer();
        $transaction = $this->transaction(static fn () => $customer->delete());

        $notices = array_filter($this->reverter()->revert($transaction, ConflictStrategy::Skip)->notices, static fn (Obstacle $notice): bool => 'points' === $notice->field);

        $this->assertSame([ObstacleKind::MaskedValue], array_column($notices, 'kind'));
    }

    public function testAMaskedColumnThatWasEmpty(): void
    {
        $this->provider->getConfiguration()->setEntities([Line::class => ['enabled' => true, 'masks' => ['currency' => MaskStrategy::Hidden]]]);
        $line = Line::create(['price' => 5, 'currency' => null]);
        $transaction = $this->transaction(static fn () => $line->delete());

        $this->reverter()->revert($transaction);

        $this->assertNull(Line::findOrFail($line->id)->currency);
    }

    public function testAMandatoryColumnAddedSinceHasTheDefaultValueOfItsModel(): void
    {
        $configuration = $this->provider->getConfiguration();
        $configuration->setEntities([Line::class => ['enabled' => true, 'ignored_columns' => ['unit']]]);
        $line = Line::create(['price' => 5]);
        $transaction = $this->transaction(static fn () => $line->delete());
        $configuration->setEntities([Line::class => ['enabled' => true]]);

        $this->reverter()->revert($transaction);

        $this->assertSame('h', Line::findOrFail($line->id)->unit);
    }

    /**
     * The name of a relation comes from an audit entry.
     */
    #[TestWith(['delete'])]
    #[TestWith(['forceDelete'])]
    #[TestWith(['namedLabels'])]
    #[TestWith(['unknown'])]
    public function testOnlyARelationIsCalled(string $method): void
    {
        $invoice = Invoice::create(['number' => 'F1']);
        $label = Label::create(['name' => 'late']);
        $transaction = $this->transaction(static fn () => $invoice->labels()->attach($label->id));
        $entry = $this->lastEntry(Invoice::class);
        $this->assertInstanceOf(Entry::class, $entry);
        $diffs = json_encode(array_replace_recursive($entry->getDiffs(), ['source' => ['field' => $method]]), JSON_THROW_ON_ERROR);
        Manager::table('invoices_audit')->where('id', $entry->id)->update(['diffs' => $diffs]);

        $this->assertSame([['unknown_field', $method]], $this->obstacles($this->reverter()->plan($transaction)));
        $this->assertNotNull($invoice->fresh());
    }

    public function testASoftDeletedModelIsRestored(): void
    {
        $label = Label::create(['name' => 'late']);
        $transaction = $this->transaction(static function () use ($label): void {
            $label->update(['name' => 'old']);
            $label->delete();
        });

        $plan = $this->reverter()->revert($transaction);

        $this->assertSame([['restore', 'Label', ['name']]], $this->summary($plan));
        $this->assertSame(['late', null], [$label->fresh()->name, $label->fresh()->deleted_at]);
    }

    /**
     * As a model that restores its children, which the action deleted too.
     */
    public function testAModelThatAListenerRestoresIsRestoredOnce(): void
    {
        [$first, $second] = [Label::create(['name' => 'a']), Label::create(['name' => 'b'])];
        $transaction = $this->transaction(static function () use ($first, $second): void {
            $second->update(['name' => 'c']);
            $second->delete();
            $first->delete();
        });
        Label::restoring(static function (Label $label) use ($first, $second): void {
            if ($label->id === $first->id) {
                Label::withTrashed()->find($second->id)?->restore();
            }
        });

        $this->reverter()->revert($transaction);

        $this->assertSame(['b', null], [$second->fresh()->name, $second->fresh()->deleted_at]);
        $diffs = \array_map(static fn (Entry $entry): array => array_keys($entry->getDiffs()), new Reader($this->provider)->createQuery(Label::class, ['object_id' => $second->id, 'page_size' => 2])->resetOrderBy()->addOrderBy('id', 'DESC')->execute());
        $this->assertSame([['name'], ['deleted_at']], $diffs);
    }

    /**
     * No order of the queries allows it, without emptying a reference.
     */
    #[TestWith([true])]
    #[TestWith([false])]
    public function testModelsThatReferToEachOther(bool $snapshot): void
    {
        $invoices = [];
        $creation = $this->transaction(static function () use (&$invoices): void {
            $first = Invoice::create(['number' => 'F1']);
            $second = Invoice::create(['number' => 'F2', 'corrects_id' => $first->id]);
            $first->update(['corrects_id' => $second->id]);
            $invoices = [$first, $second];
        });
        $rows = Manager::table('invoices')->orderBy('id')->get()->toJson();

        $plan = $this->reverter()->revert($creation);

        $this->assertSame(['update', 'delete', 'delete'], array_column($this->summary($plan), 0));
        $this->assertSame(0, Manager::table('invoices')->count());

        // the revert is an action that deleted them
        $plan = $this->reverter()->revert((string) $this->lastEntry(Invoice::class)?->transactionId);
        $this->assertSame(['create', 'create', 'update'], array_column($this->summary($plan), 0));
        $this->assertSame($rows, Manager::table('invoices')->orderBy('id')->get()->toJson());
    }

    /**
     * The row of the soft deleted one stays.
     */
    public function testASoftDeletedModelLeavesTheOnesDeletedWithIt(): void
    {
        $label = null;
        $transaction = $this->transaction(function () use (&$label): void {
            $label = Label::create(['name' => 'late', 'customer_id' => $this->customer()->id]);
            $label->invoices()->attach(Invoice::create(['number' => 'F1'])->id);
        });

        $plan = $this->reverter()->revert($transaction);

        $this->assertSame([], $plan->obstacles);
        $this->assertSame([0, 0, 0], [Manager::table('customers')->count(), Manager::table('invoices')->count(), Manager::table('invoice_label')->count()]);
        $label = Label::withTrashed()->find($label?->id);
        $this->assertSame([true, null], [$label?->trashed(), $label?->customer_id]);

        $this->reverter()->revert((string) $this->lastEntry(Label::class)?->transactionId, ConflictStrategy::Skip);
        $this->assertSame([1, 1, 1], [Label::query()->whereNotNull('customer_id')->count(), Manager::table('invoices')->count(), Manager::table('invoice_label')->count()]);
    }

    /**
     * It stays there, its row does not prevent the deletion of the customer.
     */
    public function testAModelCreatedThenPutInTheTrash(): void
    {
        $label = null;
        $transaction = $this->transaction(function () use (&$label): void {
            $label = Label::create(['name' => 'late', 'customer_id' => $this->customer()->id]);
        });
        $label?->update(['name' => 'changed since']);
        $label?->delete();

        $plan = $this->reverter()->revert($transaction);

        $this->assertSame([], $plan->obstacles);
        $this->assertSame(['update', 'delete'], array_column($this->summary($plan), 0));
        $this->assertSame(0, Manager::table('customers')->count());
        $label = Label::withTrashed()->find($label?->id);
        $this->assertSame(['changed since', true, null], [$label?->name, $label?->trashed(), $label?->customer_id]);
    }

    public function testASoftDeletedModelKeepsItsLinks(): void
    {
        $invoice = Invoice::create(['number' => 'F1']);
        $transaction = $this->transaction(static fn () => Label::create(['name' => 'late'])->invoices()->attach($invoice->id));

        $plan = $this->reverter()->revert($transaction);

        $this->assertSame([['delete', 'Label', []]], $this->summary($plan));
        $this->assertSame(1, Manager::table('invoice_label')->count());
    }

    public function testALinkOfAModelWhoseKeyIsAnObject(): void
    {
        $this->provider->getConfiguration()->setEntities(array_fill_keys([CastLabel::class, Invoice::class], ['enabled' => true]));
        $this->transaction(static fn () => CastLabel::create(['name' => 'late'])->invoices()->attach(Invoice::create(['number' => 'F1'])->id));

        $plan = $this->reverter()->revert((string) $this->lastEntry(Invoice::class)?->transactionId);

        $this->assertSame(['unlink', 'delete', 'delete'], array_column($this->summary($plan), 0));
        $this->assertSame(0, Manager::table('invoice_label')->count());
    }

    /**
     * The reference that is written last does not move them.
     */
    public function testTheDatesOfModelsThatReferToEachOther(): void
    {
        [$first, $second] = [$this->customer(), $this->customer('Bob')];
        $first->update(['sponsor_id' => $second->id, 'updated_at' => '2020-01-01 00:00:00']);
        $second->update(['sponsor_id' => $first->id, 'updated_at' => '2020-01-01 00:00:00']);
        $transaction = $this->transaction(static function () use ($first, $second): void {
            $first->refresh()->update(['sponsor_id' => null, 'updated_at' => '2020-01-01 00:00:00']);
            $second->delete();
            $first->delete();
        });

        $this->reverter()->revert($transaction, ConflictStrategy::Skip);

        $this->assertSame([[$second->id, '2020-01-01 00:00:00'], [$first->id, '2020-01-01 00:00:00']], Manager::table('customers')->orderBy('id')->get()->map(static fn (object $row): array => [$row->sponsor_id, $row->updated_at])->all());
    }

    public function testAModelLinkedToManyOthers(): void
    {
        $ids = \array_map(static fn (int $i): string => \sprintf('01ARZ3NDEKTSV4RRFFQ69G%04d', $i), range(1, 1_100));
        foreach (array_chunk($ids, 100) as $chunk) {
            Manager::table('labels')->insert(\array_map(static fn (string $id): array => ['id' => $id, 'name' => $id], $chunk));
        }

        $invoice = null;
        $transaction = $this->transaction(static function () use ($ids, &$invoice): void {
            $invoice = Invoice::create(['number' => 'F1']);
            $invoice->labels()->attach($ids);
        });

        $this->assertSame([], $this->reverter()->plan($transaction)->obstacles);

        Manager::table('labels')->insert(['id' => '01ARZ3NDEKTSV4RRFFQ69G9999', 'name' => 'since']);
        Manager::table('invoice_label')->insert(['invoice_id' => $invoice?->id, 'label_id' => '01ARZ3NDEKTSV4RRFFQ69G9999']);
        $this->assertSame(['referenced'], array_column($this->obstacles($this->reverter()->plan($transaction)), 0));
    }

    /**
     * SQLite keeps the text, which the queries of the application look for.
     */
    public function testADateIsWrittenAsItWas(): void
    {
        $line = Line::create(['unit' => 'h', 'day' => '2026-01-02']);
        $transaction = $this->transaction(static fn () => $line->update(['day' => '2026-02-03']));

        $this->reverter()->revert($transaction);

        $this->assertSame('2026-01-02', Manager::table('lines')->value('day'));
    }

    /**
     * The entries write {} and [] the same way, but the snapshot of a removal holds the text of the document.
     */
    #[TestWith([true])]
    #[TestWith([false])]
    public function testTheEmptyObjectsOfADeletedDocument(bool $snapshot): void
    {
        $line = Line::create(['options' => ['theme' => 'light', 'filters' => new \stdClass(), 'list' => []], 'extra' => ['a' => []]]);
        $transaction = $this->transaction(static fn () => $line->delete());

        $plan = $this->reverter()->revert($transaction);

        $options = Line::findOrFail($line->id)->options;
        $this->assertSame([$snapshot, []], [$options->filters instanceof \stdClass, $options->list]);
        $this->assertSame($snapshot ? [] : ['options'], array_column($plan->notices, 'field'), 'Eloquent writes the empty documents of an array as lists.');
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function testTheEmptyObjectsOfADocumentChangedBeforeItsDeletion(bool $snapshot): void
    {
        $this->assertSame($snapshot, $this->provider->getConfiguration()->isFullSnapshotOnRemoveEnabled());
        $line = Line::create(['options' => ['filters' => [], 'theme' => 'light']]);
        $transaction = $this->transaction(static function () use ($line): void {
            $line->update(['options' => ['filters' => new \stdClass(), 'theme' => 'dark']]);
            $line->delete();
        });

        $plan = $this->reverter()->revert($transaction);

        $this->assertSame(['light', []], [Line::findOrFail($line->id)->options->theme, Line::findOrFail($line->id)->options->filters]);
        $this->assertSame(['options'], array_column($plan->notices, 'field'));
    }

    /**
     * A slug, a token…: the listeners of "creating" and "saving" take the model for a new one.
     */
    #[TestWith(['creating'])]
    #[TestWith(['saving'])]
    public function testAListenerDoesNotReplaceTheValuesOfThePlan(string $event): void
    {
        $invoice = Invoice::create(['number' => 'F1']);
        $transaction = $this->transaction(static fn () => $invoice->delete());
        $dispatcher = Model::getEventDispatcher();
        $dispatcher->listen('eloquent.'.$event.': '.Invoice::class, static function (Invoice $invoice): void {
            $invoice->number = 'new';
        });

        $this->reverter()->revert($transaction);

        $this->assertSame('F1', Invoice::findOrFail($invoice->id)->number);
        $this->assertSame($dispatcher, Model::getEventDispatcher());
        $this->assertSame('new', Invoice::create(['number' => 'F2'])->number);
    }

    public function testAListenerMayChangeTheModelOnceItIsCreatedAgain(): void
    {
        $invoice = Invoice::create(['number' => 'F1']);
        $transaction = $this->transaction(static fn () => $invoice->delete());
        Invoice::created(static fn (Invoice $invoice): bool => $invoice->update(['number' => 'F1 (again)']));

        $this->reverter()->revert($transaction);

        $this->assertSame('F1 (again)', Invoice::findOrFail($invoice->id)->number);
    }

    /**
     * Its entries are read with the ones of the other models of its table.
     */
    public function testAModelThatIsNotAuditedAnyMoreIsAnObstacle(): void
    {
        [$customer, $invoice] = [$this->customer(), Invoice::create(['number' => 'F1'])];
        $transaction = $this->transaction(static function () use ($customer, $invoice): void {
            $customer->delete();
            $invoice->delete();
        });
        $entry = $this->lastEntry(Invoice::class);
        $this->assertInstanceOf(Entry::class, $entry);
        $diffs = json_encode(array_replace_recursive(['source' => $entry->getDiffSource(), 'changes' => $entry->getDiffs()], ['source' => ['class' => 'App\Models\Bill']]), JSON_THROW_ON_ERROR);
        Manager::table('invoices_audit')->where('id', $entry->id)->update(['diffs' => $diffs]);

        $plan = $this->reverter()->plan($transaction, ConflictStrategy::Skip);

        $this->assertSame([['unsupported', null]], $this->obstacles($plan));
        $this->assertSame('App\Models\Bill#'.$entry->objectId, (string) $plan->obstacles[0]->object);
    }

    /**
     * The revert would leave no entry.
     */
    #[TestWith(['model'])]
    #[TestWith(['auditor'])]
    public function testAModelWhoseAuditIsDisabledIsAnObstacle(string $disabled): void
    {
        $invoice = Invoice::create(['number' => 'F1']);
        $transaction = $this->transaction(static fn () => $invoice->update(['number' => 'F2']));
        match ($disabled) {
            'model' => $this->provider->getConfiguration()->disableAuditFor(Invoice::class),
            'auditor' => $this->provider->getAuditor()->getConfiguration()->disable(),
        };

        $this->assertSame([['unsupported', null]], $this->obstacles($this->reverter()->plan($transaction, ConflictStrategy::Skip)));
    }

    /**
     * Eloquent does not know the default values of the database until the model is read again.
     */
    public function testAColumnThatTheDatabaseFilledIsNotSetToNull(): void
    {
        $line = Line::create(['price' => 3]);
        $transaction = $this->transaction(static fn () => $line->update(['quantity' => 5, 'price' => 4]));

        $this->assertSame([['unreadable_value', 'quantity']], $this->obstacles($this->reverter()->plan($transaction)));
        $this->reverter()->revert($transaction, ConflictStrategy::Skip);

        $line = Line::findOrFail($line->id);
        $this->assertSame([3, 5], [(int) $line->price, (int) $line->quantity]);
    }

    /**
     * Its entry may mix the document and its label.
     */
    public function testALabelledDocumentIsNotReadable(): void
    {
        $this->provider->getConfiguration()->setEntities([Customer::class => ['enabled' => true, 'diff_label_resolvers' => ['settings' => CategoryLabelResolver::class]]]);
        $customer = $this->customer();
        $transaction = $this->transaction(static fn () => $customer->update(['settings' => ['color' => 'blue']]));

        $this->assertSame([['unreadable_value', 'settings']], $this->obstacles($this->reverter()->plan($transaction)));
    }

    /**
     * What a form gives, without a cast.
     */
    public function testANumberWrittenItsOwnWay(): void
    {
        $line = Line::create(['price' => 1, 'rate' => 1.5]);
        $transaction = $this->transaction(static fn () => $line->update(['price' => '05', 'rate' => '.5']));

        $this->reverter()->revert($transaction);

        $line = Line::findOrFail($line->id);
        $this->assertSame([1, 1.5], [(int) $line->price, (float) $line->rate]);
    }

    /**
     * Every database but SQLite writes them its own way: the entry holds the values that the application gave.
     */
    #[TestWith(['9:30', '9:30:00'])]
    #[TestWith(['09:30:15', '09:30:15'])]
    public function testATimeAndADecimalThatTheDatabaseWritesItsOwnWay(string $time, string $stored): void
    {
        $line = Line::create(['starts_at' => '08:00', 'rate' => 1.5]);
        $transaction = $this->transaction(static fn () => $line->update(['starts_at' => $time, 'rate' => 100 / 3]));
        $this->reverter()->revert($transaction);
        $this->assertSame(['08:00', 1.5], [mb_substr((string) Line::findOrFail($line->id)->starts_at, 0, 5), (float) Line::findOrFail($line->id)->rate]);

        $transaction = $this->transaction(static fn () => Line::create(['starts_at' => $time, 'rate' => 100 / 3]));
        $this->reverter()->revert($transaction);
        $this->assertSame(1, Line::count());

        $line = Line::create(['starts_at' => $time]);
        $transaction = $this->transaction(static fn () => $line->delete());
        $this->reverter()->revert($transaction);
        $this->assertStringContainsString(mb_rtrim($stored, ':0'), (string) Line::findOrFail($line->id)->starts_at);
    }

    /**
     * Eloquent does not tell it: attach() ignores it, detach() returns 0.
     */
    #[TestWith(['creating'])]
    #[TestWith(['deleting'])]
    public function testAListenerMayRefuseALink(string $event): void
    {
        [$invoice, $label] = [Invoice::create(['number' => 'F1']), Label::create(['name' => 'A'])];
        $attached = $this->transaction(static fn () => $invoice->labels()->attach($label->id));
        $transaction = 'deleting' === $event ? $attached : $this->transaction(static fn () => $invoice->labels()->detach($label->id));
        InvoiceLabel::{$event}(static fn (): bool => false);

        try {
            $this->reverter()->revert($transaction);
            $this->fail('A listener refused the change.');
        } catch (RevertException $exception) {
            $this->assertSame([['rejected', null]], $this->obstacles($exception->plan));
        }

        $this->assertSame('deleting' === $event ? 1 : 0, $invoice->labels()->count());
    }

    /**
     * The entry of the creation does not tell a null from the default value of the database.
     */
    public function testAnEmptyColumnMayTakeTheDefaultValueOfTheDatabase(): void
    {
        [$customer, $told] = [$this->customer('Ann', ['points' => null]), $this->customer('Bob', ['points' => 2])];
        $transaction = $this->transaction(static function () use ($customer, $told): void {
            $customer->delete();
            $told->delete();
        });

        $plan = $this->reverter()->revert($transaction, ConflictStrategy::Skip);

        $this->assertSame([5, 2], [(int) Customer::findOrFail($customer->id)->points, (int) Customer::findOrFail($told->id)->points]);
        $notices = array_filter($plan->notices, static fn (Obstacle $notice): bool => ObstacleKind::UnknownState === $notice->kind);
        $this->assertSame([[(string) $customer->id, 'points']], array_values(\array_map(static fn (Obstacle $notice): array => [$notice->object->id, $notice->field], $notices)));
    }

    /**
     * The database writes the total itself: it refuses the one of the snapshot.
     */
    #[TestWith([true])]
    #[TestWith([false])]
    public function testAGeneratedColumnIsLeftToTheDatabase(bool $snapshot): void
    {
        $this->assertSame($snapshot, $this->provider->getConfiguration()->isFullSnapshotOnRemoveEnabled());
        $line = Line::create(['price' => 5, 'quantity' => 3])->fresh();
        $transaction = $this->transaction(static fn () => $line->delete());

        $plan = $this->reverter()->revert($transaction);

        $this->assertArrayNotHasKey('total', $plan->operations[0]->values);
        $this->assertSame(15, (int) Line::findOrFail($line->id)->total);
    }

    /**
     * The keys that the action did not change are written back as they are.
     */
    public function testTheEmptyObjectsOfADocumentStayObjects(): void
    {
        $line = Line::create(['options' => ['theme' => 'light', 'filters' => new \stdClass(), 'list' => []], 'extra' => ['a' => 1]]);
        Manager::table('lines')->where('id', $line->id)->update(['extra' => '{"a": 1, "filters": {}, "deep": [{"empty": {}, "list": []}]}']);
        $line = $line->fresh();
        $transaction = $this->transaction(static function () use ($line): void {
            $line->options = ['theme' => 'dark', 'filters' => new \stdClass(), 'list' => []];
            $line->save();
            Manager::table('lines')->where('id', $line->id)->update(['extra' => '{"a": 1, "filters": {}, "deep": [{"empty": {}, "list": []}]}']);
        });
        $extra = $this->transaction(static fn () => $line->update(['extra' => ['b' => 1] + $line->extra]));
        Manager::table('lines')->where('id', $line->id)->update(['extra' => '{"a": 1, "b": 1, "filters": {}, "deep": [{"empty": {}, "list": []}]}']);

        $this->reverter()->revert([$transaction, $extra]);

        $row = \array_map(static fn (mixed $value): string => str_replace(' ', '', (string) $value), (array) Manager::table('lines')->find($line->id));
        foreach (['"theme":"light"', '"filters":{}', '"list":[]'] as $part) {
            $this->assertStringContainsString($part, $row['options']);
        }

        $this->assertStringNotContainsString('"b"', $row['extra']);
        foreach (['"filters":{}', '"empty":{}', '"list":[]'] as $part) {
            $this->assertStringContainsString($part, $row['extra']);
        }
    }

    public function testTwoTextsThatLookLikeTheSameNumberDiffer(): void
    {
        $line = Line::create(['version' => '1.1']);
        $transaction = $this->transaction(static fn () => $line->update(['version' => '1.10']));

        $this->reverter()->revert($transaction);

        $this->assertSame('1.1', $line->fresh()->version);
    }

    /**
     * The entry holds the date as it was written, the database gives it back with the offset of its session.
     */
    #[TestWith(['2026-07-01 10:00:00+0200', '2026-07-01 08:00:00+00:00'])]
    #[TestWith(['2026-07-01 10:00:00', '2026-07-01 14:00:00+00:00'])]
    public function testADateWithATimeZoneKeepsItsInstant(string $date, string $utc): void
    {
        $connection = Manager::connection();
        if ('pgsql' !== $connection->getDriverName()) {
            $this->markTestSkipped('Only PostgreSQL stores an instant.');
        }

        $connection->statement("SET TIME ZONE 'America/New_York'");
        $line = Line::create();
        $line->setRawAttributes(['paid_at' => $date, 'version' => 'A'] + $line->getAttributes())->save();
        $transaction = $this->transaction(static fn () => $line->delete());

        $this->reverter()->revert($transaction);
        $connection->statement("SET TIME ZONE 'UTC'");
        $this->assertSame(new \DateTimeImmutable($utc)->getTimestamp(), new \DateTimeImmutable((string) Line::findOrFail($line->id)->getRawOriginal('paid_at'))->getTimestamp());

        $connection->statement("SET TIME ZONE 'America/New_York'");
        Line::create(['paid_at' => $date]);
        $this->assertTrue($this->reverter()->plan((string) $this->lastEntry(Line::class)->transactionId)->isExecutable(), 'The row still holds this date.');
    }

    /**
     * What the action created goes first: its unique value is needed by the model created again.
     */
    public function testAModelReplacedByAnotherOneWithTheSameUniqueValue(): void
    {
        $customer = $this->customer();
        $first = Invoice::create(['number' => 'F1', 'customer_id' => $customer->id]);
        $other = Invoice::create(['number' => 'F9']);
        $second = null;
        $transaction = $this->transaction(static function () use ($first, $other, &$second): void {
            $first->delete();
            $second = Invoice::create(['number' => 'F1']);
            $other->update(['number' => 'F10']);
        });

        $plan = $this->reverter()->revert($transaction);

        $this->assertSame(['delete', 'update', 'create'], array_column($this->summary($plan), 0));
        $this->assertSame([$first->id, null], [Invoice::where('number', 'F1')->sole()->id, $second->fresh()]);
    }

    /**
     * A deletion waits for the rows that refer to it, an update for the model it refers to.
     */
    public function testTheOrderOfTheOperationsFollowsTheReferences(): void
    {
        $ann = $this->customer();
        $invoice = Invoice::create(['number' => 'F1', 'customer_id' => $ann->id]);
        $transaction = $this->transaction(function () use ($ann, $invoice): void {
            $bob = $this->customer('Bob');
            $group = Invoice::create(['number' => 'G', 'customer_id' => $bob->id]);
            $invoice->update(['customer_id' => $bob->id, 'corrects_id' => $group->id]);
            $ann->delete();
        });

        $plan = $this->reverter()->revert($transaction, ConflictStrategy::Skip);

        $this->assertSame(['create', 'update', 'delete', 'delete'], array_column($this->summary($plan), 0));
        $this->assertSame(['Customer', 'Invoice', 'Invoice', 'Customer'], array_column($this->summary($plan), 1));
        $this->assertSame([$ann->id, null], [(int) $invoice->fresh()->customer_id, $invoice->fresh()->corrects_id]);
        $this->assertSame(1, Customer::count());
    }

    public function testThePlanWrittenIsTheOneThatWasConfirmed(): void
    {
        $customer = $this->customer();
        $transaction = $this->transaction(static fn () => $customer->update(['name' => 'Bob']));
        $confirmed = $this->reverter()->plan($transaction, ConflictStrategy::Overwrite)->fingerprint();
        $customer->update(['name' => 'Carl']);

        try {
            $this->reverter()->revert($transaction, ConflictStrategy::Overwrite, $confirmed);
            $this->fail('The customer was renamed since the confirmation.');
        } catch (RevertException $exception) {
            $this->assertSame([], $exception->plan->obstacles);
            $this->assertSame('Carl', $exception->plan->operations[0]->previous['name']);
        }

        $this->assertSame('Carl', $customer->fresh()->name);
        $this->reverter()->revert($transaction, ConflictStrategy::Overwrite, $this->reverter()->plan($transaction, ConflictStrategy::Overwrite)->fingerprint());
        $this->assertSame('Ann', $customer->fresh()->name);
    }

    /**
     * On MySQL, a plain SELECT before a lock would hide what another transaction commits while the lock is waited for.
     */
    public function testEveryModelIsLockedBeforeAnythingIsRead(): void
    {
        $customer = $this->customer();
        $invoice = Invoice::create(['number' => 'F1']);
        $transaction = $this->transaction(static function () use ($customer, $invoice): void {
            $customer->update(['name' => 'Bob']);
            $invoice->update(['number' => 'F2']);
        });
        $locks = [];
        Manager::connection()->listen(static function (QueryExecuted $query) use (&$locks): void {
            if (str_starts_with($query->sql, 'select') && str_contains($query->sql, 'for update')) {
                $locks[] = $query->sql;
            }
        });
        $pdo = Manager::connection()->getPdo();
        $log = StatementLog::attach($pdo);

        try {
            $this->reverter()->revert($transaction);
        } finally {
            StatementLog::detach($pdo);
        }

        $first = $log->firstExecution('SELECT customers');
        $this->assertNotNull($first);
        $this->assertSame($first + 1, $log->firstExecution('SELECT invoices'));
        // SQLite has no lock on a row
        $this->assertGreaterThanOrEqual('sqlite' === Manager::connection()->getDriverName() ? 0 : 2, \count($locks));
    }

    public function testAValueTakenSinceIsRefusedByTheDatabase(): void
    {
        $invoice = Invoice::create(['number' => 'F1']);
        $transaction = $this->transaction(static function () use ($invoice): void {
            $invoice->update(['number' => 'F2']);
            Invoice::create(['number' => 'F3']);
        });
        Invoice::create(['number' => 'F1']);

        try {
            $this->reverter()->revert($transaction);
            $this->fail('The number is taken.');
        } catch (RevertException $exception) {
            $this->assertSame([ObstacleKind::Rejected], array_column($exception->plan->obstacles, 'kind'));
            $this->assertSame((string) $invoice->id, $exception->plan->obstacles[0]->object->id);
            $this->assertStringNotContainsString('update ', $exception->getMessage(), 'Neither the query nor its values.');
        }

        $this->assertSame('F2', $invoice->fresh()->number);
        $this->assertSame(0, Manager::connection()->transactionLevel());
    }

    #[TestWith(['updating'])]
    #[TestWith(['deleting'])]
    #[TestWith(['creating'])]
    public function testAListenerMayRefuseAChange(string $event): void
    {
        $invoice = Invoice::create(['number' => 'F0']);
        $created = $this->lastEntry(Invoice::class)->transactionId;
        $transaction = match ($event) {
            'updating' => $this->transaction(static fn () => $invoice->update(['number' => 'F1'])),
            'deleting' => $created,
            'creating' => $this->transaction(static fn () => $invoice->delete()),
        };
        Invoice::{$event}(static fn (): bool => false);
        $rows = Manager::table('invoices')->get()->toJson();

        try {
            $this->reverter()->revert((string) $transaction);
            $this->fail('A listener refused the change.');
        } catch (RevertException $exception) {
            $this->assertSame([ObstacleKind::Rejected], array_column($exception->plan->obstacles, 'kind'));
        }

        $this->assertSame($rows, Manager::table('invoices')->get()->toJson());
    }

    public function testTheReasonThatAListenerThrowsIsTold(): void
    {
        $invoice = Invoice::create(['number' => 'F0']);
        $transaction = $this->transaction(static fn () => $invoice->update(['number' => 'F1']));
        $error = new \DomainException('The invoice was sent.');
        Invoice::updating(static function () use (&$error): never {
            throw $error;
        });

        try {
            $this->reverter()->revert($transaction);
            $this->fail('A listener refused the change.');
        } catch (RevertException $exception) {
            $this->assertSame([ObstacleKind::Rejected], array_column($exception->plan->obstacles, 'kind'));
            $this->assertStringContainsString('The invoice was sent.', $exception->plan->obstacles[0]->message);
            $this->assertSame($error, $exception->getPrevious());
        }

        $this->assertSame('F1', $invoice->fresh()->number);

        // an error of the database is not a choice of the application
        $error = new \PDOException('The connection was lost.');
        $this->expectExceptionObject($error);
        $this->reverter()->revert($transaction);
    }

    /**
     * @param array<string, mixed> $options
     */
    #[TestWith([['ignored_columns' => ['price']]])]
    #[TestWith([['audited_columns' => ['quantity']]])]
    #[TestWith([[], true])]
    public function testAColumnThatIsNotAuditedAnyMore(array $options, bool $resolver = false): void
    {
        $line = Line::create(['price' => 1, 'quantity' => 1]);
        $transaction = $this->transaction(static fn () => $line->update(['price' => 2, 'quantity' => 2]));
        $configuration = $this->provider->getConfiguration();
        $configuration->setEntities([Line::class => ['enabled' => true] + $options]);
        if ($resolver) {
            $configuration->setIgnoredColumnsResolver(static fn (): array => ['price']);
        }

        $this->assertSame([['unreadable_value', 'price']], $this->obstacles($this->reverter()->plan($transaction)));
        $this->reverter()->revert($transaction, ConflictStrategy::Skip);
        $this->assertSame([2, 1], [(int) $line->fresh()->price, (int) $line->fresh()->quantity]);
    }

    /**
     * The "ignored_columns_resolver" decides for each model: the other ones are reverted.
     */
    public function testAColumnThatIsNotAuditedForOneModel(): void
    {
        $first = Line::create(['price' => 1]);
        $second = Line::create(['price' => 1]);
        $transaction = $this->transaction(static function () use ($first, $second): void {
            $second->update(['price' => 2]);
            $first->update(['price' => 2]);
        });
        $this->provider->getConfiguration()->setIgnoredColumnsResolver(static fn (Model $model): array => $model->is($first) ? ['price'] : []);

        $this->assertSame([['unreadable_value', 'price']], $this->obstacles($this->reverter()->plan($transaction)));
        $this->reverter()->revert($transaction, ConflictStrategy::Skip);
        $this->assertSame([2, 1], [(int) $first->fresh()->price, (int) $second->fresh()->price]);
    }

    #[TestWith([['ignored_columns' => ['customer_id']]])]
    #[TestWith([['masks' => ['customer_id' => 'hidden']]])]
    #[TestWith([[], true])]
    public function testAForeignKeyThatIsNotAuditedTellsTheOrder(array $options, bool $resolver = false): void
    {
        $configuration = $this->provider->getConfiguration();
        $configuration->setEntities([Customer::class => ['enabled' => true], Invoice::class => ['enabled' => true] + $options]);
        if ($resolver) {
            $configuration->setIgnoredColumnsResolver(static fn (Model $model): array => $model instanceof Invoice ? ['customer_id'] : []);
        }

        $transaction = $this->transaction(function (): void {
            $invoice = Invoice::create(['number' => 'F1']);
            $invoice->update(['customer_id' => $this->customer()->id]);
        });

        $plan = $this->reverter()->revert($transaction, ConflictStrategy::Skip);

        $this->assertSame([['delete', 'Invoice', []], ['delete', 'Customer', []]], $this->summary($plan));
        $this->assertSame([0, 0], [Customer::count(), Invoice::count()]);
    }

    public function testAColumnOfADeletedModelThatIsNotAuditedAnyMore(): void
    {
        $line = Line::create(['price' => 1, 'quantity' => 1]);
        $transaction = $this->transaction(static fn () => $line->delete());
        $this->provider->getConfiguration()->setEntities([Line::class => ['enabled' => true, 'ignored_columns' => ['price']]]);

        $this->assertSame([['unreadable_value', 'price']], $this->obstacles($this->reverter()->plan($transaction)));
    }

    public function testARestorationIsUndoneWhenItsDateIsNotAuditedAnyMore(): void
    {
        $label = Label::create(['name' => 'late']);
        $this->transaction(static fn () => $label->delete());
        $transaction = $this->transaction(static fn () => $label->restore());
        $this->provider->getConfiguration()->setEntities([Label::class => ['enabled' => true, 'ignored_columns' => ['deleted_at']]]);

        $this->reverter()->revert($transaction);
        $this->assertTrue($label->fresh()->trashed());
    }

    public function testADocumentReplacedByNull(): void
    {
        $line = Line::create(['extra' => ['a' => 1, 'b' => ['c' => null]]]);
        $transaction = $this->transaction(static fn () => $line->update(['extra' => null]));
        $this->reverter()->revert($transaction);
        $this->assertSame(['a' => 1, 'b' => ['c' => null]], $line->fresh()->extra);

        // null when it was deleted: its entries do not tell it from an empty document
        $line->fresh()->update(['extra' => null]);
        $plan = $this->reverter()->revert($this->transaction(static fn () => $line->delete()));
        $this->assertSame([[ObstacleKind::UnknownState, 'extra']], \array_map(static fn (Obstacle $notice): array => [$notice->kind, $notice->field], $plan->notices));
        $this->assertNull(Line::find($line->id)?->extra);
    }

    public function testAModelReplacedByAnotherWithTheSameKey(): void
    {
        $invoice = Invoice::create(['number' => 'F1']);
        $transaction = $this->transaction(static function () use ($invoice): void {
            $invoice->delete();
            new Invoice()->forceFill(['id' => $invoice->id, 'number' => 'F2'])->save();
        });

        $this->reverter()->revert($transaction);
        $this->assertSame('F1', Invoice::find($invoice->id)?->number);
    }

    public function testARevertMadeForAnAgentBelongsToItsRun(): void
    {
        $invoice = Invoice::create(['number' => 'F1']);
        $transaction = $this->transaction(static fn () => $invoice->update(['number' => 'F2']));
        $this->provider->getAuditor()->getConfiguration()->getBlameContextStack()->run(BlameContext::agent('support', 'undo', run: 'run_1'), fn (): RevertPlan => $this->reverter()->revert($transaction));

        $entry = $this->lastEntry(Invoice::class);
        $this->assertSame('revert', $entry->via['type'] ?? null);
        $this->assertSame([$entry->transactionId], $this->reverter()->findAgentRun('run_1'));
        $this->assertSame($entry->id, $this->lastEntry(Invoice::class, ['blame_origin' => 'agent'])?->id);
    }

    public function testAColumnThatNeedsAValue(): void
    {
        $this->provider->getConfiguration()->setEntities([Customer::class => ['enabled' => true], Label::class => ['enabled' => true], Invoice::class => ['enabled' => true, 'ignored_columns' => ['number']]]);
        $invoice = Invoice::create(['number' => 'F1']);
        $transaction = $this->transaction(static fn () => $invoice->delete());

        $this->assertSame([['missing_value', 'number']], $this->obstacles($this->reverter()->plan($transaction, ConflictStrategy::Skip)));
    }

    public function testARevertInsideATransactionFollowsIt(): void
    {
        $invoice = Invoice::create(['number' => 'F1']);
        $transaction = $this->transaction(static fn () => $invoice->update(['number' => 'F2']));
        $last = $this->lastEntry(Invoice::class)->id;

        Manager::connection()->beginTransaction();
        $this->reverter()->revert($transaction);
        Manager::connection()->rollBack();
        $this->assertSame('F2', $invoice->fresh()->number);
        $this->assertSame($last, $this->lastEntry(Invoice::class)->id);

        Manager::connection()->beginTransaction();
        $this->reverter()->revert($transaction);
        Manager::connection()->commit();
        $this->assertSame('F1', $invoice->fresh()->number);
        $this->assertSame('revert', $this->lastEntry(Invoice::class)->via['type'] ?? null);
    }

    public function testTheRunOfAnAgentIsRevertedAsAWhole(): void
    {
        $invoice = Invoice::create(['number' => 'F1']);
        $stack = $this->provider->getAuditor()->getConfiguration()->getBlameContextStack();
        $first = $stack->run(BlameContext::agent('support', 'rename', run: 'run_1'), fn (): string => $this->transaction(static fn () => $invoice->update(['number' => 'F2'])));
        $second = $stack->run(BlameContext::agent('support', 'rename', run: 'run_1'), fn (): string => $this->transaction(static fn () => $invoice->update(['number' => 'F3'])));
        $stack->run(new BlameContext('import', data: ['run' => 'run_2']), fn (): string => $this->transaction(static fn () => Invoice::create(['number' => 'F9'])));

        $this->assertSame([$first, $second], $this->reverter()->findAgentRun('run_1'));
        $this->assertSame([], $this->reverter()->findAgentRun('run_2'));

        $this->reverter()->revert([$first, $second]);
        $this->assertSame('F1', $invoice->fresh()->number);
    }

    public function testInvalidTransactions(): void
    {
        foreach (['Give the id' => [], 'There is no audit entry' => '01ARZ3NDEKTSV4RRFFQ69G5FAV'] as $message => $transactions) {
            try {
                $this->reverter()->plan($transactions);
                $this->fail($message);
            } catch (InvalidArgumentException $exception) {
                $this->assertStringContainsString($message, $exception->getMessage());
            }
        }
    }

    private function createAndInitEloquentProvider(): void
    {
        $this->provider = $this->createEloquentProvider($this->createProviderConfiguration(['full_snapshot_on_remove' => true === ($this->providedData()[0] ?? false)]));
    }

    private function configureEntities(): void
    {
        $this->provider->getConfiguration()->setEntities(array_fill_keys([Customer::class, Invoice::class, Label::class, Line::class], ['enabled' => true]));
    }

    private function setupEntitySchemas(): void
    {
        Model::encryptUsing(new TextEncrypter());
        $schema = Manager::schema();
        $schema->enableForeignKeyConstraints();
        $schema->create('currencies', static function (Blueprint $table): void {
            $table->id();
            $table->string('name');
        });
        $schema->create('customers', static function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('level', 10);
            $table->decimal('balance', 10, 2);
            $table->boolean('active');
            $table->date('born_on')->nullable();
            $table->json('settings')->nullable();
            $table->text('code')->nullable();
            $table->dateTime('seen_at', 3)->nullable();
            $table->string('secret')->nullable();
            $table->integer('points')->nullable()->default(5);
            $table->string('note')->nullable();
            $table->string('nickname')->default('');
            $table->foreignId('sponsor_id')->nullable()->constrained('customers');
            $table->timestamps();
        });
        $schema->create('invoices', static function (Blueprint $table): void {
            $table->id();
            $table->string('number')->unique();
            $table->foreignId('customer_id')->nullable()->constrained('customers');
            $table->foreignId('corrects_id')->nullable()->constrained('invoices');
            $table->foreignId('currency_id')->nullable()->constrained('currencies');
        });
        $schema->create('labels', static function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->string('name');
            $table->foreignId('customer_id')->nullable()->constrained('customers');
            $table->softDeletes();
        });
        $schema->create('lines', static function (Blueprint $table): void {
            $table->id();
            $table->integer('price')->default(0);
            $table->integer('quantity')->default(1);
            $table->integer('total')->nullable()->storedAs('price * quantity');
            $table->json('options')->nullable();
            $table->json('extra')->nullable();
            $table->string('version')->nullable();
            $table->string('currency')->nullable();
            $table->string('unit');
            $table->timestampTz('paid_at')->nullable();
            $table->time('starts_at')->nullable();
            $table->decimal('rate', 8, 2)->nullable();
            $table->date('day')->nullable();
        });
        $schema->create('invoice_label', static function (Blueprint $table): void {
            $table->foreignId('invoice_id')->constrained('invoices');
            $table->foreignUlid('label_id')->constrained('labels');
            $table->integer('position')->nullable();
        });
    }

    /**
     * @param array<string, mixed> $attributes
     */
    private function customer(string $name = 'Ann', array $attributes = []): Customer
    {
        return Customer::create($attributes + [
            'name' => $name, 'level' => Level::Gold, 'balance' => '12.5', 'active' => true, 'born_on' => '1990-02-03',
            'settings' => ['color' => 'red', 'sizes' => [1, 2]], 'code' => 'c0de', 'seen_at' => '2026-01-02 03:04:05.12',
            'secret' => 'secret', 'note' => 'note', 'points' => 1, 'updated_at' => '2020-01-01 00:00:00',
        ]);
    }

    private function transaction(\Closure $callback): string
    {
        Manager::connection()->transaction(static fn () => $callback());
        $entries = array_filter(\array_map(fn (string $class): ?Entry => $this->lastEntry($class), array_filter([Customer::class, Invoice::class, Label::class, Line::class], $this->provider->hasAuditTable(...))));
        usort($entries, static fn (Entry $a, Entry $b): int => strcmp((string) $b->transactionId, (string) $a->transactionId));

        return (string) $entries[0]->transactionId;
    }

    /**
     * @param array<string, mixed> $options
     */
    private function lastEntry(string $class, array $options = []): ?Entry
    {
        $entries = new Reader($this->provider)->createQuery($class, $options + ['page_size' => 1])->resetOrderBy()->addOrderBy('id', 'DESC')->execute();

        return $entries[0] ?? null;
    }

    private function reverter(): Reverter
    {
        return new Reverter($this->provider);
    }

    /**
     * @return array<string, mixed>
     */
    private function row(Customer $customer): array
    {
        $row = (array) Manager::table('customers')->find($customer->id);
        $row['settings'] = null === $row['settings'] ? null : json_decode((string) $row['settings'], true);

        return $row;
    }

    /**
     * @return list<array{string, string, list<string>}>
     */
    private function summary(RevertPlan $plan): array
    {
        return \array_map(static fn (RevertOperation $operation): array => [
            $operation->kind->value,
            mb_substr((string) mb_strrchr($operation->object->class, '\\'), 1),
            array_keys($operation->values),
        ], $plan->operations);
    }

    /**
     * @return list<array{string, ?string}>
     */
    private function obstacles(RevertPlan $plan): array
    {
        return \array_map(static fn (Obstacle $obstacle): array => [$obstacle->kind->value, $obstacle->field], $plan->obstacles);
    }
}
