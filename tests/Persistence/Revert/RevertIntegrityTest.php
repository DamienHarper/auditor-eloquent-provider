<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Eloquent\Tests\Persistence\Revert;

use DH\Auditor\Blame\BlameContext;
use DH\Auditor\Exception\RevertException;
use DH\Auditor\Integrity\KeyPair;
use DH\Auditor\Model\Entry;
use DH\Auditor\Provider\Eloquent\Persistence\Integrity\IntegrityManager;
use DH\Auditor\Provider\Eloquent\Persistence\Reader\Query;
use DH\Auditor\Provider\Eloquent\Persistence\Reader\Reader;
use DH\Auditor\Provider\Eloquent\Persistence\Revert\Reverter;
use DH\Auditor\Provider\Eloquent\Tests\Fixtures\Revert\Invoice;
use DH\Auditor\Provider\Eloquent\Tests\Fixtures\Revert\Label;
use DH\Auditor\Provider\Eloquent\Tests\Traits\Schema\SchemaSetupTrait;
use DH\Auditor\Revert\ConflictStrategy;
use DH\Auditor\Revert\ObstacleKind;
use Illuminate\Database\Capsule\Manager;
use Illuminate\Database\Schema\Blueprint;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;

/**
 * Agents and reverts on chained audit tables.
 *
 * @internal
 */
#[Small]
final class RevertIntegrityTest extends TestCase
{
    use SchemaSetupTrait;

    public function testTheChainsStayValid(): void
    {
        $label = Label::create(['name' => 'late']);
        $invoice = $this->byAgent(static function () use ($label): Invoice {
            $invoice = Invoice::create(['number' => 'F1']);
            $invoice->labels()->attach($label->id);

            return $invoice;
        });
        $created = $this->lastTransaction(Invoice::class);
        $this->byAgent(static fn () => $invoice->update(['number' => 'É « ü » "x"']));
        $renamed = $this->lastTransaction(Invoice::class);
        $manager = new IntegrityManager($this->provider);
        foreach (array_keys($manager->getChainedTables()) as $table) {
            $manager->seal($table);
        }

        $reverter = new Reverter($this->provider);
        $this->assertSame([$created, $renamed], $reverter->findAgentRun('run-1'));
        $reverter->revert($renamed);
        $this->assertChainsAreValid();
        $reverter->revert($created);
        $this->assertNull(Invoice::find($invoice->id));
        $this->assertChainsAreValid();
        // the revert of the revert creates the invoice again
        $reverter->revert($this->lastTransaction(Invoice::class), ConflictStrategy::Skip);
        $this->assertSame('F1', Invoice::find($invoice->id)?->number);
        $this->assertChainsAreValid();
        $this->assertSame('revert', $this->lastEntry(Invoice::class)->via['type'] ?? null);
    }

    public function testWhatAnAlteredEntryHoldsIsNotWritten(): void
    {
        $invoice = Invoice::create(['number' => 'F1']);
        $invoice->update(['number' => 'F2']);
        $transaction = $this->lastTransaction(Invoice::class);
        $id = $this->alterLastEntry(Invoice::class, '"F1"', '"F9"');

        foreach (ConflictStrategy::cases() as $strategy) {
            try {
                new Reverter($this->provider)->revert($transaction, $strategy);
                $this->fail('The entry was modified.');
            } catch (RevertException $exception) {
                $this->assertSame([ObstacleKind::Altered], array_column($exception->plan->obstacles, 'kind'));
                $this->assertSame(Invoice::class.'#'.$invoice->id, (string) $exception->plan->obstacles[0]->object);
                $this->assertStringContainsString(\sprintf('its audit entry %d ("invoices_audit")', $id), $exception->plan->obstacles[0]->message);
            }
        }

        // an erasure that is recorded makes the chain valid, not the erased value
        new IntegrityManager($this->provider)->recordRedaction('invoices_audit', $id);
        $this->assertChainsAreValid();
        $this->assertSame([ObstacleKind::Altered], array_column(new Reverter($this->provider)->plan($transaction)->obstacles, 'kind'));
        $this->assertSame('F2', $invoice->fresh()->number);
    }

    /**
     * Without its hash, an entry looks like the ones written before the chain.
     */
    public function testAnEntryThatLostItsHashIsAltered(): void
    {
        $invoice = Invoice::create(['number' => 'F1']);
        $invoice->update(['number' => 'F2']);
        $transaction = $this->lastTransaction(Invoice::class);
        $id = $this->alterLastEntry(Invoice::class, '"F1"', '"F9"');
        $lost = ['hash' => null, 'previous_hash' => null];
        Manager::table('invoices_audit')->where('id', $id)->update($lost);
        $this->assertSame([ObstacleKind::Altered], array_column(new Reverter($this->provider)->plan($transaction)->obstacles, 'kind'));

        // written before the chain
        Manager::table('invoices_audit')->where('id', '<=', $id)->update($lost);
        $this->assertSame([], new Reverter($this->provider)->plan($transaction)->obstacles);
    }

    public function testAnAlteredEntryOfTheHistoryOfADeletedModelIsToldToo(): void
    {
        $invoice = Invoice::create(['number' => 'F1']);
        $this->alterLastEntry(Invoice::class, '"F1"', '"F9"');
        $invoice->delete();

        $plan = new Reverter($this->provider)->plan($this->lastTransaction(Invoice::class));

        $this->assertSame([ObstacleKind::Altered], array_column($plan->obstacles, 'kind'));
    }

    public function testTheObjectThatAnAlteredEntryNamesIsNotTrusted(): void
    {
        $invoice = Invoice::create(['number' => 'F1']);
        $invoice->update(['number' => 'F2']);
        // the same id, in another table
        $this->alterLastEntry(Invoice::class, 'Revert\\\Invoice"', 'Revert\\\Customer"');

        $plan = new Reverter($this->provider)->plan($this->lastTransaction(Invoice::class));

        $this->assertSame([ObstacleKind::Altered], array_column($plan->obstacles, 'kind'));
        $this->assertSame(Invoice::class.'#'.$invoice->id, (string) $plan->obstacles[0]->object);
    }

    private function createAndInitEloquentProvider(): void
    {
        $this->provider = $this->createEloquentProvider($this->createProviderConfiguration([
            'integrity' => true,
            'integrity_signing_key' => KeyPair::generate()->secretKey,
        ]));
    }

    private function configureEntities(): void
    {
        $this->provider->getConfiguration()->setEntities(array_fill_keys([Invoice::class, Label::class], ['enabled' => true]));
    }

    private function setupEntitySchemas(): void
    {
        $schema = Manager::schema();
        $schema->create('invoices', static function (Blueprint $table): void {
            $table->id();
            $table->string('number')->unique();
        });
        $schema->create('labels', static function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->string('name');
            $table->softDeletes();
        });
        $schema->create('invoice_label', static function (Blueprint $table): void {
            $table->foreignId('invoice_id')->constrained('invoices');
            $table->foreignUlid('label_id')->constrained('labels');
            $table->integer('position')->nullable();
        });
    }

    private function byAgent(\Closure $change): mixed
    {
        return $this->provider->getAuditor()->getConfiguration()->getBlameContextStack()
            ->run(BlameContext::agent('l’agent "support"', tool: 'rename', call: 'c/1', run: 'run-1'), static fn (): mixed => Manager::connection()->transaction(static fn (): mixed => $change()))
        ;
    }

    private function lastEntry(string $class): Entry
    {
        return new Reader($this->provider)->createQuery($class)->resetOrderBy()->addOrderBy(Query::ID, 'DESC')->limit(1)->execute()[0];
    }

    private function lastTransaction(string $class): string
    {
        return (string) $this->lastEntry($class)->transactionId;
    }

    /**
     * Someone who can write in the database replaces a value in the last entry of a model.
     */
    private function alterLastEntry(string $class, string $from, string $to): int
    {
        $id = (int) $this->lastEntry($class)->id;
        $entry = Manager::table(new Reader($this->provider)->getEntityAuditTableName($class))->where('id', $id);
        $diffs = $entry->value('diffs');
        $this->assertIsString($diffs);
        $this->assertStringContainsString($from, $diffs);
        $entry->update(['diffs' => str_replace($from, $to, $diffs)]);

        return $id;
    }

    private function assertChainsAreValid(): void
    {
        $manager = new IntegrityManager($this->provider);
        $tables = array_keys($manager->getChainedTables());
        $this->assertContains('invoices_audit', $tables);
        foreach ($tables as $table) {
            $report = $manager->verify($table);
            $this->assertTrue($report->isValid(), $table);
            $this->assertSame([], $report->getViolations(), $table);
        }
    }
}
