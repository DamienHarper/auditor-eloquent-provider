<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Eloquent\Tests\Persistence\Integrity;

use DH\Auditor\Event\CheckpointCreatedEvent;
use DH\Auditor\Event\LifecycleEvent;
use DH\Auditor\Exception\CheckpointDispatchException;
use DH\Auditor\Exception\InvalidArgumentException;
use DH\Auditor\Exception\ProviderException;
use DH\Auditor\Exception\TimestampException;
use DH\Auditor\Integrity\Anchor\NdjsonCheckpointLog;
use DH\Auditor\Integrity\Checkpoint;
use DH\Auditor\Integrity\CheckpointKind;
use DH\Auditor\Integrity\EntryHasher;
use DH\Auditor\Integrity\IntegrityReport;
use DH\Auditor\Integrity\KeyPair;
use DH\Auditor\Integrity\Timestamp\Timestamp;
use DH\Auditor\Integrity\Timestamp\TimestampAuthorityInterface;
use DH\Auditor\Integrity\Violation;
use DH\Auditor\Integrity\ViolationKind;
use DH\Auditor\Model\RetentionPolicy;
use DH\Auditor\Provider\Eloquent\Auditing\Integrity\KnownHeads;
use DH\Auditor\Provider\Eloquent\Auditing\Snapshot\Snapshotter;
use DH\Auditor\Provider\Eloquent\Configuration;
use DH\Auditor\Provider\Eloquent\Persistence\Integrity\IntegrityManager;
use DH\Auditor\Provider\Eloquent\Persistence\Retention\RetentionPruner;
use DH\Auditor\Provider\Eloquent\Persistence\Schema\SchemaManager;
use DH\Auditor\Provider\Eloquent\Service\StorageService;
use DH\Auditor\Provider\Eloquent\Tests\Fixtures\HookedStatement;
use DH\Auditor\Provider\Eloquent\Tests\Fixtures\Integrity\FakeTimestampAuthority;
use DH\Auditor\Provider\Eloquent\Tests\Fixtures\Model\Author;
use DH\Auditor\Provider\Eloquent\Tests\Fixtures\Model\ChainedTag;
use DH\Auditor\Provider\Eloquent\Tests\Fixtures\Model\Comment;
use DH\Auditor\Provider\Eloquent\Tests\Fixtures\Model\Post;
use DH\Auditor\Provider\Eloquent\Tests\Fixtures\Model\SharedComment;
use DH\Auditor\Provider\Eloquent\Tests\Fixtures\Model\Tag;
use DH\Auditor\Provider\Eloquent\Tests\Traits\Schema\BlogSchemaSetupTrait;
use DH\Auditor\Provider\ProviderInterface;
use Illuminate\Database\Capsule\Manager;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\MySqlConnection;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\SQLiteConnection;
use Illuminate\Database\SqlServerConnection;
use Illuminate\Events\Dispatcher;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Uid\Ulid;

/**
 * Chained audit tables of the Eloquent provider, end to end: entries written by model events, verified, sealed,
 * pruned and redacted.
 *
 * @internal
 */
#[Small]
final class IntegrityManagerTest extends TestCase
{
    use BlogSchemaSetupTrait;

    private static ?KeyPair $keyPair = null;

    /**
     * @var array<string, mixed>
     */
    private array $options = ['integrity' => true];

    /**
     * @var array<string, array<string, mixed>>
     */
    private array $entityOptions = [];

    #[DataProvider('provideWrittenEntriesFormIntactChainsCases')]
    public function testWrittenEntriesFormIntactChains(int|string $batchSize): void
    {
        $this->rebuild(['batch_size' => $batchSize]);
        $this->writeBlog();

        foreach ([Author::class, Post::class, Comment::class, Tag::class] as $entity) {
            $report = $this->verify($entity);
            $this->assertTrue($report->isValid(), $entity.': '.json_encode($report->toArray()));
            $this->assertGreaterThan(0, $report->entries);
            $this->assertSame($this->head($entity), $report->lastHash);
        }
    }

    /**
     * @return iterable<string, array{int|string}>
     */
    public static function provideWrittenEntriesFormIntactChainsCases(): iterable
    {
        yield 'one INSERT per entry' => [0];

        yield 'multi-row INSERT' => [2];

        yield 'auto' => ['auto'];
    }

    public function testEveryChainedEntryIsLinkedToTheOneBeforeIt(): void
    {
        $previous = EntryHasher::GENESIS;
        foreach ($this->rows(Author::class) as $row) {
            $this->assertSame($previous, $row['previous_hash']);
            $this->assertSame(EntryHasher::hash($row, $previous), $row['hash']);
            $previous = $row['hash'];
        }

        $this->assertNotSame(EntryHasher::GENESIS, $previous);
    }

    public function testAChangeInAutoCommitModeIsChainedInATransactionOfItsOwn(): void
    {
        $author = Author::query()->firstOrFail();
        $author->fullname = 'John Doe';
        $author->save();

        $this->assertSame(0, $this->connection()->transactionLevel());
        $this->assertTrue($this->verify(Author::class)->isValid());
    }

    public function testAFailedWriteRollsBackTheHeadInAutoCommitMode(): void
    {
        $head = $this->head(Author::class);
        $this->connection()->getSchemaBuilder()->table($this->auditTable(Author::class), static function ($table): void {
            $table->dropColumn('blame');
        });

        $author = Author::query()->firstOrFail();
        $author->fullname = 'Someone else';

        try {
            $author->save();
            $this->fail('The audit entry should not be written.');
        } catch (\PDOException) {
        }

        $this->assertSame(0, $this->connection()->transactionLevel());
        $this->assertSame($head, $this->head(Author::class));
    }

    public function testAModifiedEntryIsFound(): void
    {
        $row = $this->rows(Author::class)[1];
        $this->connection()->update(\sprintf('UPDATE %s SET blame_id = ? WHERE id = ?', $this->auditTable(Author::class)), ['42', $row['id']]);

        $this->assertFindings([[ViolationKind::ModifiedEntry, (int) $row['id']]], $this->verify(Author::class));
    }

    public function testADeletedEntryIsFound(): void
    {
        $rows = $this->rows(Author::class);
        $this->connection()->delete(\sprintf('DELETE FROM %s WHERE id = ?', $this->auditTable(Author::class)), [$rows[1]['id']]);

        $this->assertFindings([[ViolationKind::BrokenLink, (int) $rows[2]['id']]], $this->verify(Author::class));
    }

    public function testDeletedLastEntriesAreFoundByTheHead(): void
    {
        $rows = $this->rows(Author::class);
        $this->connection()->delete(\sprintf('DELETE FROM %s WHERE id = ?', $this->auditTable(Author::class)), [$rows[array_key_last($rows)]['id']]);

        $this->assertFindings([[ViolationKind::HeadMismatch, null]], $this->verify(Author::class));
    }

    public function testEntriesWrittenBeforeTheTableWasChainedAreANotice(): void
    {
        $this->rebuild(seed: false);
        $this->insertUnchainedEntry(Author::class);
        $this->writeBlog();

        $report = $this->verify(Author::class);
        $this->assertTrue($report->isValid());
        $this->assertSame(1, $report->entriesBeforeActivation);
        $this->assertSame([ViolationKind::EntriesBeforeActivation], \array_map(static fn (Violation $notice): ViolationKind => $notice->kind, $report->getNotices()));
    }

    public function testAnEntryDispatchedOutsideOfACommitIsChained(): void
    {
        $this->rebuild(seed: false);
        $this->dispatchEntry(Author::class, '1', 'P1D');
        $this->dispatchEntry(Author::class, '2', 'PT1H');
        $this->assertSame(0, $this->connection()->transactionLevel());

        $report = $this->verify(Author::class);
        $this->assertTrue($report->isValid());
        $this->assertSame(2, $report->entries);
    }

    public function testAnEntryDispatchedInsideATransactionIsChained(): void
    {
        $this->connection()->transaction(function (): void {
            $this->dispatchEntry(Author::class, '1', 'P1D');
            $this->dispatchEntry(Author::class, '2', 'PT1H');
        });

        $this->assertTrue($this->verify(Author::class)->isValid());
    }

    public function testHeadsFoundByAnEntryDispatchedInsideATransactionAreNotRemembered(): void
    {
        $this->rebuild(seed: false);
        $connection = $this->connection();
        $connection->beginTransaction();
        // the first creates the head, the second finds it: both in a transaction rolled back
        $this->dispatchEntry(Author::class, '1', 'P1D');
        $this->dispatchEntry(Author::class, '2', 'PT1H');
        $connection->rollBack();

        $known = (fn (): KnownHeads => $this->knownHeads)->call($this->provider);
        $this->assertFalse($known->has($connection->getPdo(), $this->auditTable(Author::class)));
        $this->dispatchEntry(Author::class, '3', 'PT1M');
        $this->assertTrue($this->verify(Author::class)->isValid());
    }

    public function testTablesOfModelsNotChainedHaveNoHashColumns(): void
    {
        $this->entityOptions = [Tag::class => ['integrity' => false]];
        $this->rebuild();

        $this->assertNotContains('hash', $this->columns(Tag::class));
        $this->assertContains('hash', $this->columns(Post::class));
        $this->assertNull($this->head(Tag::class));
        $this->assertArrayNotHasKey($this->auditTable(Tag::class), new IntegrityManager($this->provider)->getChainedTables());
    }

    public function testAModelCanBeChainedAlone(): void
    {
        $this->options = [];
        $this->entityOptions = [Post::class => ['integrity' => true]];
        $this->rebuild();

        $this->assertSame([$this->auditTable(Post::class)], array_keys(new IntegrityManager($this->provider)->getChainedTables()));
        $this->assertNotContains('hash', $this->columns(Author::class));
        $this->assertTrue($this->verify(Post::class)->isValid());
    }

    public function testTurningTheIntegrityOfAChainedTableOffIsRefused(): void
    {
        $this->provider = $this->createEloquentProvider($this->createProviderConfiguration());
        $this->configureEntities();

        try {
            new SchemaManager($this->provider)->updateAuditSchema();
            $this->fail('The update should be refused.');
        } catch (InvalidArgumentException $exception) {
            $this->assertStringContainsString('The audit table "authors_audit" is chained, but its "integrity" option is off', $exception->getMessage());
            $this->assertStringContainsString('its rows of "audit_verification"', $exception->getMessage());
        }

        $this->assertContains('hash', $this->columns(Author::class));
    }

    /**
     * @param 'createAuditTable'|'createIntegrityTables'|'updateAuditTable' $method
     */
    #[DataProvider('provideAnUnsupportedDatabaseIsRefusedCases')]
    public function testAnUnsupportedDatabaseIsRefused(string $method): void
    {
        $connection = $this->createStub(SqlServerConnection::class);
        $connection->method('getDriverName')->willReturn('sqlsrv');
        $storageService = new StorageService('sqlsrv', $connection);
        $schemaManager = new SchemaManager($this->provider);

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('needs MySQL, MariaDB, PostgreSQL or SQLite: the "sqlsrv" driver is not supported');

        match ($method) {
            'createIntegrityTables' => $schemaManager->createIntegrityTables($storageService),
            default => $schemaManager->{$method}($this->auditTable(Author::class), $storageService),
        };
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideAnUnsupportedDatabaseIsRefusedCases(): iterable
    {
        yield 'audit table created' => ['createAuditTable'];

        yield 'audit table updated' => ['updateAuditTable'];

        yield 'integrity tables' => ['createIntegrityTables'];
    }

    public function testAnEntryThatCannotBeWrittenLeavesTheChainAsItWas(): void
    {
        $this->rebuild(['batch_size' => 0]);
        if (!$this->connection() instanceof SQLiteConnection) {
            $this->markTestSkipped('The INSERT is refused by an SQLite trigger.');
        }

        // another storage provider stores the entry: the failure of this one is ignored
        $other = $this->createStub(ProviderInterface::class);
        $other->method('supportsStorage')->willReturn(true);
        $this->provider->getAuditor()->registerProvider($other);
        $this->connection()->statement(\sprintf(
            "CREATE TRIGGER refuse_john BEFORE INSERT ON %s WHEN NEW.diffs LIKE '%%John%%' BEGIN SELECT RAISE(ABORT, 'refused'); END",
            $this->auditTable(Author::class),
        ));
        $count = \count($this->rows(Author::class));

        $this->connection()->transaction(static function (): void {
            foreach (['John', 'Chuck'] as $name) {
                $author = new Author();
                $author->fullname = $name;
                $author->email = mb_strtolower($name).'@example.com';
                $author->save();
            }
        });

        $this->assertCount($count + 1, $this->rows(Author::class));
        $this->assertTrue($this->verify(Author::class)->isValid());
    }

    public function testModelsSharingAnAuditTableMustAgree(): void
    {
        $configuration = $this->createProviderConfiguration(['integrity' => true, 'table_suffix' => '_audit']);
        $this->createEloquentProvider($configuration);
        $configuration->setEntities([
            Comment::class => ['enabled' => true],
            // a model of the same table
            SharedComment::class => ['enabled' => true, 'integrity' => false],
        ]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('share the audit table');

        $configuration->getChainedAuditTables();
    }

    public function testAnInvalidIntegrityOptionIsRefused(): void
    {
        $this->entityOptions = [Post::class => ['integrity' => 'yes']];

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('"integrity" must be a boolean or null');

        $this->rebuild();
    }

    public function testTheAttributeOptionIsKeptWhenTheConfigurationLeavesItNull(): void
    {
        $configuration = $this->createProviderConfiguration();
        $this->createEloquentProvider($configuration);
        $configuration->setEntities([ChainedTag::class => ['enabled' => true, 'integrity' => null]]);

        $this->assertTrue($configuration->isIntegrityEnabled(ChainedTag::class));

        $configuration->setEntities([ChainedTag::class => ['enabled' => true, 'integrity' => false]]);

        $this->assertFalse($configuration->isIntegrityEnabled(ChainedTag::class));
    }

    public function testSealingSignsTheLastEntry(): void
    {
        $events = [];
        $this->provider->getAuditor()->getEventDispatcher()->addListener(CheckpointCreatedEvent::class, static function (CheckpointCreatedEvent $event) use (&$events): void {
            $events[] = $event->checkpoint;
        });
        $manager = new IntegrityManager($this->provider);

        $checkpoint = $manager->seal($this->auditTable(Author::class));

        $rows = $this->rows(Author::class);
        $this->assertInstanceOf(Checkpoint::class, $checkpoint);
        $this->assertSame(CheckpointKind::Seal, $checkpoint->kind);
        $this->assertSame((int) $rows[array_key_last($rows)]['id'], $checkpoint->entryId);
        $this->assertSame($rows[array_key_last($rows)]['hash'], $checkpoint->entryHash);
        $this->assertNull($checkpoint->previousHash);
        $this->assertSame(KeyPair::keyId(self::keyPair()->publicKey), $checkpoint->keyId);
        $this->assertNotNull($checkpoint->id);
        $this->assertSame([$checkpoint], $events);
        $this->assertNull($manager->seal($this->auditTable(Author::class)), 'Nothing new to seal.');
        $stored = $manager->getCheckpoints($this->auditTable(Author::class));
        $this->assertCount(1, $stored);
        $this->assertSame([$checkpoint->id, $checkpoint->payload(), $checkpoint->signature, 'ed25519'], [$stored[0]->id, $stored[0]->payload(), $stored[0]->signature, $stored[0]->algorithm]);

        $report = $this->verify(Author::class);
        $this->assertTrue($report->isValid());
        $this->assertSame(1, $report->checkpoints);
    }

    public function testAListenerThatFailsLeavesTheCheckpointStored(): void
    {
        $this->dispatchEntry(Author::class, '1', 'P1D');
        $failure = new \RuntimeException('Unreachable storage.');
        $this->provider->getAuditor()->getEventDispatcher()->addListener(CheckpointCreatedEvent::class, static function () use ($failure): never {
            throw $failure;
        });
        $manager = new IntegrityManager($this->provider);

        try {
            $manager->seal($this->auditTable(Author::class));
            $this->fail('The failure of the listener is reported.');
        } catch (CheckpointDispatchException $checkpointDispatchException) {
            $this->assertSame($failure, $checkpointDispatchException->getPrevious());
            $stored = $manager->getCheckpoints($this->auditTable(Author::class));
            $this->assertCount(1, $stored);
            $this->assertSame($stored[0]->id, $checkpointDispatchException->checkpoint->id);
            $this->assertSame($stored[0]->payload(), $checkpointDispatchException->checkpoint->payload());
        }
    }

    public function testSealsAreChained(): void
    {
        $manager = new IntegrityManager($this->provider);
        $first = $manager->seal($this->auditTable(Author::class));
        $this->dispatchEntry(Author::class, '9', 'PT1H');
        $second = $manager->seal($this->auditTable(Author::class));

        $this->assertInstanceOf(Checkpoint::class, $first);
        $this->assertInstanceOf(Checkpoint::class, $second);
        $this->assertSame($first->hash(), $second->previousHash);
        $this->assertTrue($this->verify(Author::class)->isValid());
    }

    public function testAnEmptyTableIsSealedAtTheStartOfItsChain(): void
    {
        $this->rebuild(seed: false);

        $checkpoint = new IntegrityManager($this->provider)->seal($this->auditTable(Author::class));

        $this->assertInstanceOf(Checkpoint::class, $checkpoint);
        $this->assertNull($checkpoint->entryId);
        $this->assertSame(EntryHasher::GENESIS, $checkpoint->entryHash);
        $this->assertTrue($this->verify(Author::class)->isValid());
    }

    public function testSealingNeedsASigningKey(): void
    {
        $this->options = ['integrity' => true, 'integrity_signing_key' => null];
        $this->rebuild();

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('integrity_signing_key');

        new IntegrityManager($this->provider)->seal($this->auditTable(Author::class));
    }

    public function testTheSigningKeyIsCheckedBeforeAnyTableIsSealed(): void
    {
        new IntegrityManager($this->provider)->assertCanSeal();

        $this->options = ['integrity' => true, 'integrity_signing_key' => null];
        $this->rebuild();

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('integrity_signing_key');

        new IntegrityManager($this->provider)->assertCanSeal();
    }

    public function testVerifyingFromTheLastSealReadsOnlyTheEntriesAfterIt(): void
    {
        $manager = new IntegrityManager($this->provider);
        $manager->seal($this->auditTable(Author::class));
        $sealed = $this->rows(Author::class);
        $this->dispatchEntry(Author::class, '9', 'PT1M');

        // an entry modified before the seal is not read again
        $this->connection()->update(\sprintf('UPDATE %s SET blame_id = ? WHERE id = ?', $this->auditTable(Author::class)), ['42', $sealed[0]['id']]);

        $report = $manager->verify($this->auditTable(Author::class), true);
        $this->assertTrue($report->isValid());
        $this->assertSame(1, $report->entries);
        $this->assertFalse($manager->verify($this->auditTable(Author::class))->isValid());
    }

    public function testAModifiedSealedEntryIsFound(): void
    {
        $seal = new IntegrityManager($this->provider)->seal($this->auditTable(Author::class));
        $this->assertInstanceOf(Checkpoint::class, $seal);

        // the whole chain rewritten after the entry was modified, head included: only the seal tells
        $this->rewriteChain(Author::class, static fn (array $row): array => ['blame_id' => '42'] + $row);

        $this->assertFindings([[ViolationKind::CheckpointMismatch, $seal->entryId]], $this->verify(Author::class));
    }

    public function testACheckpointOfAnotherAlgorithmIsStoredWhole(): void
    {
        $seal = new IntegrityManager($this->provider)->seal($this->auditTable(Author::class));
        $this->assertInstanceOf(Checkpoint::class, $seal);
        // the size of a post-quantum signature (ML-DSA-65, base64 encoded)
        $signature = base64_encode(random_bytes(3_309));
        $this->connection()->update(\sprintf('UPDATE %s SET algorithm = ?, signature = ? WHERE id = ?', $this->configuration()->getCheckpointTableName()), ['ml-dsa-65', $signature, $seal->id]);

        $stored = new IntegrityManager($this->provider)->getCheckpoints($this->auditTable(Author::class));
        $this->assertSame(['ml-dsa-65', $signature], [$stored[0]->algorithm, $stored[0]->signature]);
        $findings = \array_map(static fn (Violation $violation): ViolationKind => $violation->kind, $this->verify(Author::class)->getViolations());
        $this->assertSame([ViolationKind::UnsupportedAlgorithm], $findings);
    }

    public function testCheckpointsAreTimestampedOncePerAuthority(): void
    {
        $first = new FakeTimestampAuthority('first');
        $second = new FakeTimestampAuthority('second');
        $this->rebuild(['integrity_timestamp_authorities' => [$first, $second]]);
        $manager = new IntegrityManager($this->provider);
        $table = $this->auditTable(Author::class);
        $seal = $manager->seal($table);
        $this->assertInstanceOf(Checkpoint::class, $seal);

        [$timestamped, $failures] = $manager->timestamp($table);

        $this->assertSame([], $failures);
        $this->assertCount(2, $timestamped);
        $this->assertSame([$seal->hash()], $first->hashes);
        $this->assertSame([$seal->hash()], $second->hashes);
        $stored = $manager->getCheckpoints($table)[0];
        $this->assertSame(['first', 'second'], \array_map(static fn (Timestamp $timestamp): string => $timestamp->authority, $stored->timestamps));
        $this->assertSame($seal->payload(), $stored->payload(), 'the signed payload is unchanged');
        $this->assertSame([[], []], $manager->timestamp($table));

        $report = $this->verify(Author::class);
        $this->assertTrue($report->isValid());
        $this->assertContains(ViolationKind::UnverifiedTimestamps, \array_map(static fn (Violation $notice): ViolationKind => $notice->kind, $report->getNotices()));
    }

    public function testAnAuthorityThatFailsDoesNotStopTheOthers(): void
    {
        $down = new FakeTimestampAuthority('down', fails: true);
        $this->rebuild(['integrity_timestamp_authorities' => [$down, new FakeTimestampAuthority('up')]]);
        $manager = new IntegrityManager($this->provider);
        $table = $this->auditTable(Author::class);
        $manager->seal($table);

        [$timestamped, $failures] = $manager->timestamp($table);
        $this->assertCount(1, $timestamped);
        $this->assertCount(1, $failures);
        $this->assertStringContainsString('down cannot be reached', $failures[0]->getMessage());

        $down->fails = false;
        [$timestamped, $failures] = $manager->timestamp($table);
        $this->assertCount(1, $timestamped);
        $this->assertSame([], $failures);
        $this->assertSame(['up', 'down'], \array_map(static fn (Timestamp $timestamp): string => $timestamp->authority, $manager->getCheckpoints($table)[0]->timestamps));
    }

    public function testATimestampAddedMeanwhileIsKept(): void
    {
        $authority = new FakeTimestampAuthority('mine');
        $this->rebuild(['integrity_timestamp_authorities' => [$authority]]);
        $manager = new IntegrityManager($this->provider);
        $table = $this->auditTable(Author::class);
        $seal = $manager->seal($table);
        $this->assertInstanceOf(Checkpoint::class, $seal);

        $other = $seal->withTimestamp(new Timestamp('fake', 'theirs', 'dG9rZW4='));
        $this->writeTimestamps($seal, $other->timestampsColumn());
        $this->addTimestamp($manager, $seal, $authority);

        $this->assertSame(['theirs', 'mine'], \array_map(static fn (Timestamp $timestamp): string => $timestamp->authority, $manager->getCheckpoints($table)[0]->timestamps));
    }

    public function testOnlyTheCheckpointsThatVerifyAreTimestamped(): void
    {
        [$manager, $first, $authority] = $this->timestampedSeal();
        $this->dispatchEntry(Author::class, '1', 'PT1S');
        $second = $manager->seal($first->auditTable);
        $this->assertInstanceOf(Checkpoint::class, $second);
        // the first checkpoint modified, its signature no longer matches
        $this->connection()->table($this->configuration()->getCheckpointTableName())->where('id', '=', $first->id)->update(['signature' => base64_encode(random_bytes(64))]);

        [$timestamped, $failures] = $manager->timestamp($first->auditTable);

        $this->assertSame([$second->id], \array_map(static fn (Checkpoint $checkpoint): ?int => $checkpoint->id, $timestamped));
        $this->assertSame([$second->hash()], $authority->hashes);
        $this->assertSame([\sprintf('Checkpoint #%d is not timestamped: its signature does not verify. Run audit:verify.', $first->id)], \array_map(static fn (TimestampException $failure): string => $failure->getMessage(), $failures));
    }

    public function testWithoutAuthorityNoCheckpointIsReported(): void
    {
        $manager = new IntegrityManager($this->provider);
        $seal = $manager->seal($this->auditTable(Author::class));
        $this->assertInstanceOf(Checkpoint::class, $seal);
        $this->connection()->table($this->configuration()->getCheckpointTableName())->where('id', '=', $seal->id)->update(['signature' => base64_encode(random_bytes(64))]);

        $this->assertSame([[], []], $manager->timestamp($seal->auditTable));
    }

    public function testACheckpointChangedWhileItIsTimestampedIsNotTimestamped(): void
    {
        [$manager, $seal, $authority] = $this->timestampedSeal();
        $this->connection()->table($this->configuration()->getCheckpointTableName())->where('id', '=', $seal->id)->update(['created_at' => '2001-01-01 00:00:00']);

        try {
            $this->addTimestamp($manager, $seal, $authority);
            $this->fail('A checkpoint changed since it was read is not timestamped.');
        } catch (TimestampException $timestampException) {
            $this->assertSame(\sprintf('Checkpoint #%d was changed while it was timestamped: run audit:verify.', $seal->id), $timestampException->getMessage());
        }

        $this->assertSame([], $manager->getCheckpoints($seal->auditTable)[0]->timestamps);
    }

    public function testAnAuthorityThatCannotBeBuiltDoesNotStopTheOthers(): void
    {
        $broken = new class implements TimestampAuthorityInterface {
            public function getName(): string
            {
                throw new TimestampException('The timestamp authority "broken" could not be built: no client.');
            }

            public function timestamp(string $hash): Timestamp
            {
                throw new \LogicException('Not called.');
            }
        };
        $up = new FakeTimestampAuthority('up');
        $this->rebuild(['integrity_timestamp_authorities' => [$broken, $up]]);
        $manager = new IntegrityManager($this->provider);
        $seal = $manager->seal($this->auditTable(Author::class));
        $this->assertInstanceOf(Checkpoint::class, $seal);

        [$timestamped, $failures] = $manager->timestamp($seal->auditTable);

        $this->assertCount(1, $timestamped);
        $this->assertSame([$seal->hash()], $up->hashes);
        $this->assertSame(['The timestamp authority "broken" could not be built: no client.'], \array_map(static fn (TimestampException $failure): string => $failure->getMessage(), $failures));
    }

    public function testAnAuthorityThatFailsIsCalledOncePerRun(): void
    {
        $down = new FakeTimestampAuthority('down', fails: true);
        $this->rebuild(['integrity_timestamp_authorities' => [$down]]);
        $manager = new IntegrityManager($this->provider);
        $table = $this->auditTable(Author::class);
        $manager->seal($table);
        $this->dispatchEntry(Author::class, '1', 'PT1S');
        $manager->seal($table);

        [$timestamped, $failures] = $manager->timestamp($table);

        $this->assertSame([], $timestamped);
        $this->assertCount(1, $failures, 'an authority that is down is not called again for the next checkpoints');
    }

    public function testATimestampOfTheSameAuthorityAddedMeanwhileIsNotAddedTwice(): void
    {
        [$manager, $seal, $authority] = $this->timestampedSeal();
        // another run of the same authority timestamps the checkpoint first
        $this->writeTimestamps($seal, $seal->withTimestamp(new Timestamp('fake', 'mine', 'dG9rZW4='))->timestampsColumn());

        $this->addTimestamp($manager, $seal, $authority);

        $this->assertSame(['mine'], \array_map(static fn (Timestamp $timestamp): string => $timestamp->authority, $manager->getCheckpoints($seal->auditTable)[0]->timestamps));
    }

    public function testTimestampsWrittenInAnotherFormatAreKept(): void
    {
        [$manager, $seal, $authority] = $this->timestampedSeal();
        // the column as another version (or a tool) wrote it: readable, but not as this version writes it
        $this->writeTimestamps($seal, '[ { "type": "fake", "authority": "theirs", "token": "dG9rZW4=" } ]');

        $this->addTimestamp($manager, $seal, $authority);

        $this->assertSame(['theirs', 'mine'], \array_map(static fn (Timestamp $timestamp): string => $timestamp->authority, $manager->getCheckpoints($seal->auditTable)[0]->timestamps));
    }

    /**
     * @param ?list<string> $before
     */
    #[DataProvider('provideATimestampAddedByAnotherProcessBetweenTheReadAndTheUpdateIsKeptCases')]
    public function testATimestampAddedByAnotherProcessBetweenTheReadAndTheUpdateIsKept(?array $before): void
    {
        [$manager, $seal, $authority] = $this->timestampedSeal();
        $read = $seal;
        foreach ($before ?? [] as $name) {
            $read = $read->withTimestamp(new Timestamp('fake', $name, 'dG9rZW4='));
        }

        $this->writeTimestamps($seal, null === $before ? null : $read->timestampsColumn());
        // another process timestamps the checkpoint once this one has read it
        $authority->whenNamed = fn () => $this->writeTimestamps($seal, $read->withTimestamp(new Timestamp('fake', 'theirs', 'dG9rZW4='))->timestampsColumn());

        $this->addTimestamp($manager, $seal, $authority);

        $this->assertSame([...$before ?? [], 'theirs', 'mine'], \array_map(static fn (Timestamp $timestamp): string => $timestamp->authority, $manager->getCheckpoints($seal->auditTable)[0]->timestamps));
    }

    /**
     * @return iterable<string, array{?list<string>}>
     */
    public static function provideATimestampAddedByAnotherProcessBetweenTheReadAndTheUpdateIsKeptCases(): iterable
    {
        yield 'no timestamp yet' => [null];

        yield 'a timestamp already' => [['first']];
    }

    public function testACheckpointDeletedWhileItIsTimestampedFails(): void
    {
        [$manager, $seal, $authority] = $this->timestampedSeal();
        $this->connection()->table($this->configuration()->getCheckpointTableName())->where('id', '=', $seal->id)->delete();

        $this->expectException(TimestampException::class);
        $this->expectExceptionMessage('disappeared');

        $this->addTimestamp($manager, $seal, $authority);
    }

    public function testATimestampIsGivenUpAfterAFewAttempts(): void
    {
        if (!$this->connection() instanceof SQLiteConnection) {
            $this->markTestSkipped('The other process is played by an SQLite trigger.');
        }

        [$manager, $seal, $authority] = $this->timestampedSeal();
        // every update is lost, as if another process changed the column each time
        $this->connection()->statement(\sprintf('CREATE TRIGGER lost_update BEFORE UPDATE OF timestamps ON %s BEGIN SELECT RAISE(IGNORE); END', $this->configuration()->getCheckpointTableName()));

        $this->expectException(TimestampException::class);
        $this->expectExceptionMessage('could not be updated');

        $this->addTimestamp($manager, $seal, $authority);
    }

    public function testTheTimestampsAreVerified(): void
    {
        [, $seal] = $this->timestampedSeal();
        // an RFC 3161 timestamp whose token is not one
        $this->writeTimestamps($seal, $seal->withTimestamp(new Timestamp(Timestamp::RFC3161, 'forged', base64_encode('not a token')))->timestampsColumn());

        $this->assertSame([ViolationKind::InvalidTimestamp], \array_map(static fn (Violation $violation): ViolationKind => $violation->kind, $this->verify(Author::class)->getViolations()));
    }

    public function testTheAnchoredCopyFindsDeletedCheckpoints(): void
    {
        $path = sys_get_temp_dir().'/dh_auditor_anchor_'.bin2hex(random_bytes(4)).'.ndjson';
        touch($path);
        $log = new NdjsonCheckpointLog($path);
        $this->provider->getAuditor()->getEventDispatcher()->addListener(CheckpointCreatedEvent::class, static function (CheckpointCreatedEvent $event) use ($log): void {
            $log->publish($event->checkpoint);
        });

        try {
            $manager = new IntegrityManager($this->provider);
            $table = $this->auditTable(Author::class);
            $manager->seal($table);
            $this->dispatchEntry(Author::class, '1', 'PT1S');
            $last = $manager->seal($table);
            $this->assertInstanceOf(Checkpoint::class, $last);

            $report = $manager->verify($table, anchored: $log->read());
            $this->assertTrue($report->isValid());
            $this->assertSame(2, $report->anchoredCheckpoints);

            $this->connection()->table($this->configuration()->getCheckpointTableName())->where('id', '=', $last->id)->delete();
            $this->assertTrue($manager->verify($table)->isValid());
            $this->assertSame([[ViolationKind::AnchorMismatch, null]], \array_map(static fn (Violation $violation): array => [$violation->kind, $violation->entryId], $manager->verify($table, anchored: $log->read())->getViolations()));
        } finally {
            @unlink($path);
        }
    }

    public function testAdoptionChainsTheOldEntriesBeforeTheChain(): void
    {
        $this->rebuild(seed: false);
        foreach (['PT3M', 'PT2M', 'PT1M'] as $age) {
            $this->insertUnchainedEntry(Author::class, $age);
        }

        $this->writeBlog();
        $manager = new IntegrityManager($this->provider);
        $table = $this->auditTable(Author::class);
        $chained = $this->verify(Author::class)->entries;
        $this->assertSame(3, $this->verify(Author::class)->entriesBeforeActivation);

        $this->assertSame([3, $chained], $manager->adopt($table, 2, dryRun: true));
        $this->assertSame(3, $this->verify(Author::class)->entriesBeforeActivation, 'a dry run changes nothing');
        $this->assertSame([3, $chained], $manager->adopt($table, 2));

        $report = $this->verify(Author::class);
        $this->assertTrue($report->isValid(), (string) json_encode($report->toArray()));
        $this->assertSame([], $report->getNotices());
        $this->assertSame(3 + $chained, $report->entries);
        $this->assertSame($this->head(Author::class), $report->lastHash);

        $previous = EntryHasher::GENESIS;
        foreach ($this->rows(Author::class) as $row) {
            $this->assertSame($previous, $row['previous_hash']);
            $previous = $row['hash'];
        }

        $this->assertSame([0, 0], $manager->adopt($table));
        $this->dispatchEntry(Author::class, '1', 'PT1S');
        $this->assertTrue($this->verify(Author::class)->isValid());
    }

    public function testTheLegacyColumnsOfAnUpgradedTableAreCovered(): void
    {
        // a table upgraded in place keeps its schema v1 columns, read when the v2 ones are empty
        $this->rebuild(seed: false);
        $this->connection()->getSchemaBuilder()->table($this->auditTable(Author::class), static function (Blueprint $table): void {
            $table->string('blame_user')->nullable();
            $table->string('ip')->nullable();
        });
        $this->insertUnchainedEntry(Author::class);
        $old = $this->rows(Author::class)[0];
        $this->connection()->table($this->auditTable(Author::class))->where('id', '=', $old['id'])->update(['blame_user' => 'dana', 'ip' => '10.0.0.1']);
        $this->writeBlog();
        new IntegrityManager($this->provider)->adopt($this->auditTable(Author::class));
        $this->assertTrue($this->verify(Author::class)->isValid());

        // the author of an adopted v1 entry is part of its hash, and filling a legacy column of a v2 entry is found
        $rows = $this->rows(Author::class);
        $this->connection()->table($this->auditTable(Author::class))->where('id', '=', $rows[0]['id'])->update(['blame_user' => 'mallory']);
        $this->connection()->table($this->auditTable(Author::class))->where('id', '=', $rows[1]['id'])->update(['blame_user' => 'mallory']);

        $this->assertFindings([[ViolationKind::ModifiedEntry, (int) $rows[0]['id']], [ViolationKind::ModifiedEntry, (int) $rows[1]['id']]], $this->verify(Author::class));
    }

    public function testAdoptionOfOldEntriesAlone(): void
    {
        $this->rebuild(seed: false);
        $this->insertUnchainedEntry(Author::class, 'PT2M');
        $this->insertUnchainedEntry(Author::class, 'PT1M');

        $this->assertSame([2, 0], new IntegrityManager($this->provider)->adopt($this->auditTable(Author::class)));

        $rows = $this->rows(Author::class);
        $this->assertSame($rows[1]['hash'], $this->head(Author::class));
        $this->writeBlog();
        $report = $this->verify(Author::class);
        $this->assertTrue($report->isValid());
        $this->assertSame(0, $report->entriesBeforeActivation);
    }

    #[DataProvider('provideAnInterruptedAdoptionGoesOnCases')]
    public function testAnInterruptedAdoptionGoesOn(int $chainedBefore): void
    {
        $this->rebuild(seed: false);
        foreach (['PT3M', 'PT2M', 'PT1M'] as $age) {
            $this->insertUnchainedEntry(Author::class, $age);
        }

        $this->writeBlog();
        $chained = $this->verify(Author::class)->entries;
        // the first batches of an interrupted run, which recorded the adoption first
        $this->connection()->table($this->configuration()->getChainTableName())->where('audit_table', '=', $this->auditTable(Author::class))->update(['adoption' => $this->rows(Author::class)[2]['id']]);
        $previous = EntryHasher::GENESIS;
        foreach (\array_slice($this->rows(Author::class), 0, $chainedBefore) as $row) {
            $hash = EntryHasher::hash($row, $previous);
            $this->connection()->table($this->auditTable(Author::class))->where('id', '=', $row['id'])->update(['hash' => $hash, 'previous_hash' => $previous]);
            $previous = $hash;
        }

        // meanwhile, the old entries chained so far and the entries chained since the activation are verified
        $report = $this->verify(Author::class);
        $this->assertTrue($report->isValid(), (string) json_encode($report->toArray()));
        $this->assertSame([3 - $chainedBefore, $chainedBefore + $chained], [$report->entriesBeforeActivation, $report->entries]);
        $this->assertContains(ViolationKind::AdoptionInProgress, \array_map(static fn (Violation $notice): ViolationKind => $notice->kind, $report->getNotices()));

        $this->assertSame([3 - $chainedBefore, $chained], new IntegrityManager($this->provider)->adopt($this->auditTable(Author::class)));
        $report = $this->verify(Author::class);
        $this->assertTrue($report->isValid(), (string) json_encode($report->toArray()));
        $this->assertSame(3 + $chained, $report->entries);
    }

    public function testAVerificationDuringWhichAnAdoptionRunsIsRunAgain(): void
    {
        $this->rebuild(seed: false);
        $this->insertUnchainedEntry(Author::class, 'PT2M');
        $this->insertUnchainedEntry(Author::class, 'PT1M');
        $this->writeBlog();
        $table = $this->auditTable(Author::class);
        $manager = new IntegrityManager($this->provider);
        $pdo = $this->connection()->getPdo();
        $pattern = '/^select \* from [`"]?'.$table.'[`"]? where [`"]?id[`"]? > /i';
        $walks = 0;

        // another process adopts the old entries once the head is read: the entries read no longer end with it
        HookedStatement::attach($pdo, $pattern, static function () use (&$walks, $manager, $pdo, $pattern, $table): void {
            if (1 === ++$walks) {
                HookedStatement::detach($pdo);

                try {
                    $manager->adopt($table);
                } finally {
                    HookedStatement::attach($pdo, $pattern, static function () use (&$walks): void {
                        ++$walks;
                    });
                }
            }
        });

        try {
            $report = $manager->verify($table);
        } finally {
            HookedStatement::detach($pdo);
        }

        $this->assertTrue($report->isValid(), (string) json_encode($report->toArray()));
        $this->assertSame(0, $report->entriesBeforeActivation);
        $this->assertSame(\count($this->rows(Author::class)), $report->entries);
        $this->assertSame(2, $walks, 'Verified again once.');
    }

    /**
     * @param array<string, ?string> $change
     */
    #[DataProvider('provideAVerificationIsRunAgainOnlyForTheViolationsOfARaceCases')]
    public function testAVerificationIsRunAgainOnlyForTheViolationsOfARace(array $change, bool $again): void
    {
        $this->writeBlog();
        $table = $this->auditTable(Author::class);
        $chain = $this->configuration()->getChainTableName();
        $rows = $this->rows(Author::class);
        $head = $this->head(Author::class);
        $connection = $this->connection();
        $pdo = $connection->getPdo();
        $walks = 0;
        if (isset($change['previous_hash']) && 'link' === $change['previous_hash']) {
            // linked after another entry, with the hash that this link gives
            $change = ['previous_hash' => $rows[0]['previous_hash'], 'hash' => EntryHasher::hash($rows[1], (string) $rows[0]['previous_hash'])];
        }

        // the second entry changed while the head moves to the first one (a head that the entries read hold), then put back
        HookedStatement::attach($pdo, '/^select \* from [`"]?'.$table.'[`"]? where [`"]?id[`"]? > /i', static function () use (&$walks, $change, $rows, $head, $table, $chain, $connection): void {
            $values = 1 === ++$walks ? $change : array_intersect_key($rows[1], $change);
            $connection->table($table)->where('id', '=', $rows[1]['id'])->update($values);
            $connection->table($chain)->where('audit_table', '=', $table)->update(['hash' => 1 === $walks ? $rows[0]['hash'] : $head]);
        });

        try {
            $report = new IntegrityManager($this->provider)->verify($table);
        } finally {
            HookedStatement::detach($pdo);
        }

        $this->assertSame($again ? 2 : 1, $walks);
        $this->assertSame($again, $report->isValid(), (string) json_encode($report->toArray()));
    }

    /**
     * @return iterable<string, array{array<string, ?string>, bool}>
     */
    public static function provideAVerificationIsRunAgainOnlyForTheViolationsOfARaceCases(): iterable
    {
        yield 'a broken link' => [['previous_hash' => 'link'], true];

        yield 'an unchained entry' => [['hash' => null, 'previous_hash' => null], true];

        yield 'a modified entry' => [['diffs' => '{}'], false];
    }

    public function testAVerificationIsRunAgainAFewTimesAtMost(): void
    {
        $this->writeBlog();
        $table = $this->auditTable(Author::class);
        $chain = $this->configuration()->getChainTableName();
        $manager = new IntegrityManager($this->provider);
        $connection = $this->connection();
        $pdo = $connection->getPdo();
        $walks = 0;

        // a head that another process keeps moving: the verification fails each time
        $connection->table($chain)->where('audit_table', '=', $table)->update(['hash' => hash('sha256', 'forged')]);
        HookedStatement::attach($pdo, '/^select \* from [`"]?'.$table.'[`"]? where [`"]?id[`"]? > /i', static function () use (&$walks, $table, $chain, $connection): void {
            ++$walks;
            $connection->table($chain)->where('audit_table', '=', $table)->update(['hash' => hash('sha256', (string) $walks)]);
        });

        try {
            $report = $manager->verify($table);
        } finally {
            HookedStatement::detach($pdo);
        }

        $this->assertFindings([[ViolationKind::HeadMismatch, null]], $report);
        $this->assertSame(IntegrityManager::VERIFY_ATTEMPTS, $walks);

        // a violation under a head that does not move is reported at once, as one that a race cannot cause
        $walks = 0;
        HookedStatement::attach($pdo, '/^select \* from [`"]?'.$table.'[`"]? where [`"]?id[`"]? > /i', static function () use (&$walks): void {
            ++$walks;
        });

        try {
            $this->assertFindings([[ViolationKind::HeadMismatch, null]], $manager->verify($table));
            $this->assertSame(1, $walks);
        } finally {
            HookedStatement::detach($pdo);
        }
    }

    #[DataProvider('provideAnInterruptedAdoptionGoesOnCases')]
    public function testAnInterruptedAdoptionDoesNotGoOnAfterOldEntriesChangedMeanwhile(int $chainedBefore): void
    {
        $this->rebuild(seed: false);
        foreach (['PT3M', 'PT2M', 'PT1M'] as $age) {
            $this->insertUnchainedEntry(Author::class, $age);
        }

        $this->writeBlog();
        $table = $this->auditTable(Author::class);
        $rows = $this->rows(Author::class);
        $this->connection()->table($this->configuration()->getChainTableName())->where('audit_table', '=', $table)->update(['adoption' => $rows[2]['id']]);
        $previous = EntryHasher::GENESIS;
        foreach (\array_slice($rows, 0, $chainedBefore) as $row) {
            $hash = EntryHasher::hash($row, $previous);
            $this->connection()->table($table)->where('id', '=', $row['id'])->update(['hash' => $hash, 'previous_hash' => $previous]);
            $previous = $hash;
        }

        // the first old entry changed since it was chained
        $this->connection()->table($table)->where('id', '=', $rows[0]['id'])->update(['blame_id' => '666']);
        $hashes = array_column($this->rows(Author::class), 'hash', 'id');
        foreach ([true, false] as $dryRun) {
            try {
                new IntegrityManager($this->provider)->adopt($table, 1, $dryRun);
                $this->fail('The run must not go on after old entries changed meanwhile.');
            } catch (\LogicException $logicException) {
                $this->assertSame(\sprintf('The old entries of "%s" chained by the interrupted adoption were changed (at entry #%d): run audit:verify, then audit:integrity:adopt --abandon.', $table, $rows[0]['id']), $logicException->getMessage());
            }
        }

        $this->assertSame((int) $rows[2]['id'], $this->adoption(Author::class));
        $this->assertSame($hashes, array_column($this->rows(Author::class), 'hash', 'id'), 'nothing is written');
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function provideAnInterruptedAdoptionGoesOnCases(): iterable
    {
        yield 'during the old entries' => [1];

        yield 'before linking the chain again' => [3];
    }

    public function testAdoptionIsRefusedOnceATableHasACheckpoint(): void
    {
        $manager = new IntegrityManager($this->provider);
        $manager->seal($this->auditTable(Author::class));

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('has checkpoints');

        $manager->adopt($this->auditTable(Author::class));
    }

    public function testAdoptionRefusesABrokenChain(): void
    {
        $this->rebuild(seed: false);
        $this->insertUnchainedEntry(Author::class);
        $this->writeBlog();
        $rows = $this->rows(Author::class);
        $this->connection()->table($this->auditTable(Author::class))->where('id', '=', $rows[2]['id'])->update(['blame_id' => '666']);

        try {
            new IntegrityManager($this->provider)->adopt($this->auditTable(Author::class));
            $this->fail('A broken chain must be refused.');
        } catch (\LogicException $logicException) {
            $this->assertStringContainsString('is broken at entry #'.$rows[2]['id'], $logicException->getMessage());
        }

        $this->assertNull($this->rows(Author::class)[0]['hash'], 'nothing is written');
    }

    public function testAdoptionRefusesEntriesUnchainedAfterTheChainStarted(): void
    {
        $this->insertUnchainedEntry(Author::class);

        try {
            new IntegrityManager($this->provider)->adopt($this->auditTable(Author::class));
            $this->fail('An entry written around the chain must be refused.');
        } catch (\LogicException $logicException) {
            $this->assertStringContainsString('are not chained', $logicException->getMessage());
        }

        $rows = $this->rows(Author::class);
        $this->assertNull($rows[array_key_last($rows)]['hash'], 'nothing is written');

        $this->dispatchEntry(Author::class, '1', 'PT1S');
        $this->expectException(\LogicException::class);

        new IntegrityManager($this->provider)->adopt($this->auditTable(Author::class));
    }

    public function testAdoptionRefusesOldEntriesOnBothSidesOfTheChain(): void
    {
        // integrity turned off for a while: unchained entries before and after chained ones, then the chain goes on
        $this->rebuild(seed: false);
        $this->insertUnchainedEntry(Author::class, 'PT2M');
        $this->writeBlog();
        $this->insertUnchainedEntry(Author::class, 'PT1M');
        $this->dispatchEntry(Author::class, '1', 'PT1S');

        try {
            new IntegrityManager($this->provider)->adopt($this->auditTable(Author::class));
            $this->fail('Entries written around the chain must be refused.');
        } catch (\LogicException $logicException) {
            $this->assertStringContainsString('are not chained', $logicException->getMessage());
        }

        $this->assertNull($this->rows(Author::class)[0]['hash'], 'nothing is written');
    }

    public function testAdoptionRefusesAChainThatDoesNotEndWithItsHead(): void
    {
        // the last entry of the chain deleted: the entries left are a chain, which the head does not end
        $this->rebuild(seed: false);
        $this->insertUnchainedEntry(Author::class);
        $this->writeBlog();
        $rows = $this->rows(Author::class);
        $this->connection()->table($this->auditTable(Author::class))->where('id', '=', $rows[array_key_last($rows)]['id'])->delete();

        foreach ([true, false] as $dryRun) {
            try {
                new IntegrityManager($this->provider)->adopt($this->auditTable(Author::class), dryRun: $dryRun);
                $this->fail('A chain that does not end with its head must be refused.');
            } catch (\LogicException $logicException) {
                $this->assertStringContainsString('does not end with the hash of its head', $logicException->getMessage());
            }
        }

        $this->assertNull($this->rows(Author::class)[0]['hash'], 'nothing is written');
    }

    public function testAdoptionStopsWhenAnotherProcessChainsTheSameEntries(): void
    {
        $this->rebuild(seed: false);
        if (!$this->connection() instanceof SQLiteConnection) {
            $this->markTestSkipped('The other process is played by an SQLite trigger.');
        }

        $this->insertUnchainedEntry(Author::class, 'PT2M');
        $this->insertUnchainedEntry(Author::class, 'PT1M');
        [$first, $second] = $this->rows(Author::class);
        $table = $this->auditTable(Author::class);
        // once the first entry is chained, another run chains the second one
        $this->connection()->statement(\sprintf(
            "CREATE TRIGGER other_adoption AFTER UPDATE OF hash ON %s WHEN NEW.id = %d BEGIN UPDATE %s SET hash = '%s', previous_hash = NEW.hash WHERE id = %d; END",
            $table,
            $first['id'],
            $table,
            str_repeat('f', 64),
            $second['id'],
        ));

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('was chained by another process');

        new IntegrityManager($this->provider)->adopt($table);
    }

    public function testAdoptionRefusesAHeadMovedWhileTheOldEntriesWereChained(): void
    {
        $this->rebuild(seed: false);
        if (!$this->connection() instanceof SQLiteConnection) {
            $this->markTestSkipped('The other process is played by an SQLite trigger.');
        }

        // no entry chained since the activation, but the head moves meanwhile (an entry written, then deleted)
        $this->insertUnchainedEntry(Author::class);
        [$old] = $this->rows(Author::class);
        $table = $this->auditTable(Author::class);
        $this->connection()->statement(\sprintf(
            "CREATE TRIGGER moved_head AFTER UPDATE OF hash ON %s WHEN NEW.id = %d BEGIN UPDATE %s SET hash = '%s' WHERE audit_table = '%s'; END",
            $table,
            $old['id'],
            $this->configuration()->getChainTableName(),
            str_repeat('f', 64),
            $table,
        ));

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('names entries that are missing');

        new IntegrityManager($this->provider)->adopt($table);
    }

    public function testAnAdoptionInterruptedAfterTheOldEntriesMovesTheHead(): void
    {
        // every old entry chained by the interrupted run, nothing written since the activation: the head is still at
        // the genesis
        $this->rebuild(seed: false);
        $this->insertUnchainedEntry(Author::class, 'PT2M');
        $this->insertUnchainedEntry(Author::class, 'PT1M');
        $table = $this->auditTable(Author::class);
        $rows = $this->rows(Author::class);
        $this->connection()->table($this->configuration()->getChainTableName())->insert(['audit_table' => $table, 'hash' => EntryHasher::GENESIS, 'adoption' => $rows[1]['id'], 'updated_at' => '2026-12-18 00:00:00']);
        $previous = EntryHasher::GENESIS;
        foreach ($rows as $row) {
            $hash = EntryHasher::hash($row, $previous);
            $this->connection()->table($table)->where('id', '=', $row['id'])->update(['hash' => $hash, 'previous_hash' => $previous]);
            $previous = $hash;
        }

        $this->assertSame([0, 0], new IntegrityManager($this->provider)->adopt($table));
        $this->assertSame($previous, $this->head(Author::class));
        $this->assertNull($this->adoption(Author::class));
        $report = $this->verify(Author::class);
        $this->assertTrue($report->isValid(), (string) json_encode($report->toArray()));
        $this->assertSame([], $report->getNotices());
        $this->assertSame(2, $report->entries);
    }

    public function testCheckpointsAreRefusedWhileAnAdoptionIsInProgress(): void
    {
        $this->rebuild(seed: false);
        $this->insertUnchainedEntry(Author::class);
        $this->writeBlog();
        $table = $this->auditTable(Author::class);
        $rows = $this->rows(Author::class);
        $this->connection()->table($this->configuration()->getChainTableName())->where('audit_table', '=', $table)->update(['adoption' => $rows[0]['id']]);
        $manager = new IntegrityManager($this->provider);

        $this->assertContains(ViolationKind::AdoptionInProgress, \array_map(static fn (Violation $violation): ViolationKind => $violation->kind, $this->verify(Author::class)->getNotices()));

        foreach ([
            'seal' => static fn (): ?Checkpoint => $manager->seal($table),
            'redaction' => static fn (): Checkpoint => $manager->recordRedaction($table, (int) $rows[1]['id']),
            'prune' => static fn (): array => $manager->prunePrefix($table, static fn (Builder $query): Builder => $query->where('id', '<=', $rows[1]['id'])),
            'prune dry run' => static fn (): array => $manager->prunePrefix($table, static fn (Builder $query): Builder => $query->where('id', '<=', $rows[1]['id']), dryRun: true),
        ] as $kind => $write) {
            try {
                $write();
                $this->fail(\sprintf('A %s must be refused while an adoption is in progress.', $kind));
            } catch (\LogicException $logicException) {
                $this->assertStringContainsString('An adoption of the old entries of "'.$table.'" is in progress', $logicException->getMessage());
            }
        }

        $this->assertSame([], $manager->getCheckpoints($table));
        $this->assertSame($rows, $this->rows(Author::class), 'Nothing is deleted.');

        // the adoption goes on, then the checkpoints are written
        $this->assertSame([1, \count($rows) - 1], $manager->adopt($table));
        $this->assertNotContains(ViolationKind::AdoptionInProgress, \array_map(static fn (Violation $violation): ViolationKind => $violation->kind, $this->verify(Author::class)->getNotices()));
        $this->assertInstanceOf(Checkpoint::class, $manager->seal($table));
    }

    public function testAnAdoptionIsRecordedBeforeTheOldEntriesAreChained(): void
    {
        $this->rebuild(seed: false);
        if (!$this->connection() instanceof SQLiteConnection) {
            $this->markTestSkipped('The interruption is played by an SQLite trigger.');
        }

        $this->insertUnchainedEntry(Author::class, 'PT2M');
        $this->insertUnchainedEntry(Author::class, 'PT1M');
        $this->writeBlog();
        $table = $this->auditTable(Author::class);
        $rows = $this->rows(Author::class);
        // the run stops once the first old entry is chained
        $this->connection()->statement(\sprintf("CREATE TRIGGER interrupted AFTER UPDATE OF hash ON %s WHEN NEW.id = %d BEGIN SELECT RAISE(ABORT, 'interrupted'); END", $table, $rows[1]['id']));

        try {
            new IntegrityManager($this->provider)->adopt($table, 1);
            $this->fail('The run must be interrupted.');
        } catch (QueryException $queryException) {
            $this->assertStringContainsString('interrupted', $queryException->getMessage());
        }

        $this->assertSame((int) $rows[1]['id'], $this->adoption(Author::class));
        $this->assertNotNull($this->rows(Author::class)[0]['hash']);
        $this->assertSame(EntryHasher::GENESIS, $this->rows(Author::class)[0]['previous_hash']);

        $this->connection()->statement('DROP TRIGGER interrupted');
        $this->assertSame([1, \count($rows) - 2], new IntegrityManager($this->provider)->adopt($table, 1));
        $this->assertTrue($this->verify(Author::class)->isValid());
        $this->assertNull($this->adoption(Author::class));
    }

    public function testTheChecksBeforeTheAdoptionStopAtTheHeadTheyRead(): void
    {
        // entries written after the head was read: the dry run checks the chain up to that head
        $this->rebuild(seed: false);
        $this->insertUnchainedEntry(Author::class);
        $this->writeBlog();
        $table = $this->auditTable(Author::class);
        $rows = $this->rows(Author::class);
        $this->connection()->table($this->configuration()->getChainTableName())->where('audit_table', '=', $table)->update(['hash' => $rows[\count($rows) - 2]['hash']]);

        $this->assertSame([1, \count($rows) - 2], new IntegrityManager($this->provider)->adopt($table, 1, dryRun: true));

        // under the lock, the head must end the chain
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('does not end with the hash of its head');

        new IntegrityManager($this->provider)->adopt($table, 1);
    }

    #[DataProvider('provideAMissingHeadIsRefusedBeforeTheAdoptionCases')]
    public function testAMissingHeadIsRefusedBeforeTheAdoption(bool $deleted): void
    {
        $this->rebuild(seed: false);
        $this->insertUnchainedEntry(Author::class);
        $this->writeBlog();
        $table = $this->auditTable(Author::class);
        $chain = $this->connection()->table($this->configuration()->getChainTableName())->where('audit_table', '=', $table);
        $deleted ? $chain->delete() : $chain->update(['hash' => EntryHasher::GENESIS]);

        foreach ([true, false] as $dryRun) {
            try {
                new IntegrityManager($this->provider)->adopt($table, dryRun: $dryRun);
                $this->fail('A missing head must be refused.');
            } catch (\LogicException $logicException) {
                $this->assertStringContainsString('The chain head of "'.$table.'" is missing although entries are chained', $logicException->getMessage());
            }
        }

        $this->assertNull($this->rows(Author::class)[0]['hash'], 'nothing is written');
        $this->assertNull($this->adoption(Author::class));
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function provideAMissingHeadIsRefusedBeforeTheAdoptionCases(): iterable
    {
        yield 'deleted' => [true];

        yield 'at the genesis' => [false];
    }

    public function testAnOldEntryThatCannotBeHashedIsRefusedBeforeTheAdoption(): void
    {
        $this->rebuild(seed: false);
        if (!$this->connection() instanceof SQLiteConnection) {
            $this->markTestSkipped('A JSON column holds valid JSON only.');
        }

        $this->insertUnchainedEntry(Author::class, 'PT2M');
        $this->insertUnchainedEntry(Author::class, 'PT1M');
        $this->writeBlog();
        $table = $this->auditTable(Author::class);
        $rows = $this->rows(Author::class);
        $this->connection()->table($table)->where('id', '=', $rows[1]['id'])->update(['extra_data' => 'not json']);

        foreach ([true, false] as $dryRun) {
            try {
                new IntegrityManager($this->provider)->adopt($table, 1, $dryRun);
                $this->fail('An entry that cannot be hashed must be refused.');
            } catch (\LogicException $logicException) {
                $this->assertStringContainsString('Entry #'.$rows[1]['id'].' of "'.$table.'" cannot be hashed (The "extra_data" column', $logicException->getMessage());
            }
        }

        $this->assertNull($this->rows(Author::class)[0]['hash'], 'nothing is written');
        $this->assertNull($this->adoption(Author::class));
    }

    public function testAnAdoptionFinishedWhileTheHeadWasLockedIsNotAbandoned(): void
    {
        $this->rebuild(seed: false);
        if (!$this->connection() instanceof SQLiteConnection) {
            $this->markTestSkipped('The other process is played by an SQLite trigger.');
        }

        $this->insertUnchainedEntry(Author::class);
        $this->writeBlog();
        $table = $this->auditTable(Author::class);
        $chain = $this->configuration()->getChainTableName();
        $this->connection()->table($chain)->where('audit_table', '=', $table)->update(['adoption' => $this->rows(Author::class)[0]['id']]);
        // the head locked once the other run finished
        $this->connection()->statement(\sprintf('CREATE TRIGGER finished AFTER UPDATE OF hash ON %s BEGIN UPDATE %s SET adoption = NULL; END', $chain, $chain));

        $this->assertNull(new IntegrityManager($this->provider)->abandonAdoption($table));
    }

    public function testAnAdoptionStartedByAnotherProcessIsNotRecordedAgain(): void
    {
        $this->rebuild(seed: false);
        if (!$this->connection() instanceof SQLiteConnection) {
            $this->markTestSkipped('The other process is played by an SQLite trigger.');
        }

        $this->insertUnchainedEntry(Author::class);
        $this->writeBlog();
        $table = $this->auditTable(Author::class);
        $chain = $this->configuration()->getChainTableName();
        $before = $this->rows(Author::class);
        // the other process records its adoption while this one waits for the head
        $this->connection()->statement(\sprintf('CREATE TRIGGER started AFTER UPDATE OF hash ON %s WHEN NEW.adoption IS NULL BEGIN UPDATE %s SET adoption = 1; END', $chain, $chain));

        try {
            new IntegrityManager($this->provider)->adopt($table);
            $this->fail('An adoption started by another process must not be recorded again.');
        } catch (\LogicException $logicException) {
            $this->assertSame(\sprintf('An adoption of the old entries of "%s" was started by another process meanwhile: run the command again once it is finished.', $table), $logicException->getMessage());
        }

        $this->assertSame($before, $this->rows(Author::class), 'Nothing is chained.');
    }

    public function testAnAdoptionFinishedByAnotherProcessIsNotRecordedAgain(): void
    {
        $this->rebuild(seed: false);
        if (!$this->connection() instanceof SQLiteConnection) {
            $this->markTestSkipped('The other process is played by an SQLite trigger.');
        }

        $this->insertUnchainedEntry(Author::class, 'PT2M');
        $this->insertUnchainedEntry(Author::class, 'PT1M');
        $this->writeBlog();
        $table = $this->auditTable(Author::class);
        $chain = $this->configuration()->getChainTableName();
        // the other process chains the old entries, links the others and clears its adoption while this one waits for
        // the head; the last old entry tells it (the first one left, read after it, may be none by then)
        $this->connection()->statement(\sprintf("CREATE TRIGGER finished AFTER UPDATE OF hash ON %s WHEN NEW.adoption IS NULL BEGIN UPDATE %s SET hash = 'adopted' WHERE hash IS NULL AND id = (SELECT MAX(id) FROM %s WHERE hash IS NULL); END", $chain, $table, $table));

        try {
            new IntegrityManager($this->provider)->adopt($table);
            $this->fail('An adoption finished by another process must not be recorded again.');
        } catch (\LogicException $logicException) {
            $this->assertSame(\sprintf('The old entries of "%s" were adopted by another process meanwhile: run audit:verify to check its chain.', $table), $logicException->getMessage());
        }

        $this->assertFalse(new IntegrityManager($this->provider)->hasAdoptionInProgress($table), 'Nothing is recorded.');
    }

    public function testAnAdoptionAbandonedByAnotherProcessStops(): void
    {
        $this->rebuild(seed: false);
        if (!$this->connection() instanceof SQLiteConnection) {
            $this->markTestSkipped('The other process is played by an SQLite trigger.');
        }

        $this->insertUnchainedEntry(Author::class, 'PT2M');
        $this->insertUnchainedEntry(Author::class, 'PT1M');
        $this->writeBlog();
        $table = $this->auditTable(Author::class);
        $chain = $this->configuration()->getChainTableName();
        $manager = new IntegrityManager($this->provider);
        $before = $this->rows(Author::class);
        $message = \sprintf('The adoption of the old entries of "%s" was abandoned or finished by another process: run audit:verify.', $table);

        // abandoned during the second batch: it is rolled back
        $this->connection()->statement(\sprintf('CREATE TRIGGER abandoned AFTER UPDATE OF hash ON %s WHEN NEW.id = %d BEGIN UPDATE %s SET adoption = NULL; END', $table, $before[1]['id'], $chain));

        try {
            $manager->adopt($table, 1);
            $this->fail('An adoption abandoned by another process must stop.');
        } catch (\LogicException $logicException) {
            $this->assertSame($message, $logicException->getMessage());
        }

        $this->assertNull($this->rows(Author::class)[1]['hash'], 'The batch is rolled back.');
        $this->assertNotNull($this->rows(Author::class)[0]['hash'], 'The batch before is chained.');
        $this->assertTrue($manager->hasAdoptionInProgress($table));
        $this->connection()->statement('DROP TRIGGER abandoned');

        // abandoned once every old entry is chained, before the link
        $this->connection()->statement(\sprintf('CREATE TRIGGER abandoned AFTER UPDATE OF hash ON %s WHEN NEW.adoption IS NOT NULL BEGIN UPDATE %s SET adoption = NULL; END', $chain, $chain));

        try {
            $manager->adopt($table, 1);
            $this->fail('An adoption abandoned by another process must not be linked.');
        } catch (\LogicException $logicException) {
            $this->assertSame($message, $logicException->getMessage());
        }

        $this->connection()->statement('DROP TRIGGER abandoned');
        $this->assertTrue($manager->hasAdoptionInProgress($table), 'The link is rolled back.');
        $this->assertSame(2, $manager->abandonAdoption($table));
        $this->assertSame($before, $this->rows(Author::class));
    }

    public function testAnAdoptionInProgressCanBeAbandoned(): void
    {
        $this->rebuild(seed: false);
        $this->insertUnchainedEntry(Author::class, 'PT2M');
        $this->insertUnchainedEntry(Author::class, 'PT1M');
        $table = $this->auditTable(Author::class);
        $manager = new IntegrityManager($this->provider);
        // no head yet: none is created
        $this->assertFalse($manager->hasAdoptionInProgress($table));
        $this->assertNull($manager->abandonAdoption($table), 'no adoption in progress');
        $this->assertNull($this->head(Author::class));

        $this->writeBlog();
        $before = $this->rows(Author::class);
        $head = $this->head(Author::class);
        $this->assertFalse($manager->hasAdoptionInProgress($table));
        $this->assertNull($manager->abandonAdoption($table), 'no adoption in progress');

        // the old entries chained by a run that could not link the others
        $this->connection()->table($this->configuration()->getChainTableName())->where('audit_table', '=', $table)->update(['adoption' => $before[1]['id']]);
        $previous = EntryHasher::GENESIS;
        foreach (\array_slice($before, 0, 2) as $row) {
            $hash = EntryHasher::hash($row, $previous);
            $this->connection()->table($table)->where('id', '=', $row['id'])->update(['hash' => $hash, 'previous_hash' => $previous]);
            $previous = $hash;
        }

        $this->assertTrue($manager->hasAdoptionInProgress($table));

        $this->assertSame(2, $manager->abandonAdoption($table));
        $this->assertFalse($manager->hasAdoptionInProgress($table));
        $this->assertSame($before, $this->rows(Author::class), 'the table is as before the adoption');
        $this->assertSame($head, $this->head(Author::class));
        $report = $this->verify(Author::class);
        $this->assertTrue($report->isValid(), (string) json_encode($report->toArray()));
        $this->assertSame(2, $report->entriesBeforeActivation);

        // and the old entries can be adopted again
        $this->assertSame([2, \count($before) - 2], $manager->adopt($table));
        $this->assertTrue($this->verify(Author::class)->isValid());
    }

    public function testAnAdoptionInProgressIsAbandonedByBatchesFromTheLastOldEntryDown(): void
    {
        $this->rebuild(seed: false);
        foreach (['PT3M', 'PT2M', 'PT1M'] as $age) {
            $this->insertUnchainedEntry(Author::class, $age);
        }

        $this->writeBlog();
        $before = $this->rows(Author::class);
        $table = $this->auditTable(Author::class);
        $manager = new IntegrityManager($this->provider);

        // the old entries chained by a run that could not link the others
        $this->connection()->table($this->configuration()->getChainTableName())->where('audit_table', '=', $table)->update(['adoption' => $before[2]['id']]);
        $previous = EntryHasher::GENESIS;
        foreach (\array_slice($before, 0, 3) as $row) {
            $hash = EntryHasher::hash($row, $previous);
            $this->connection()->table($table)->where('id', '=', $row['id'])->update(['hash' => $hash, 'previous_hash' => $previous]);
            $previous = $hash;
        }

        $chained = $this->rows(Author::class);

        // interrupted after its first batch: the last old entry is unchained, the others are still a chain from the genesis
        $pdo = $this->connection()->getPdo();
        $batches = 0;
        HookedStatement::attach($pdo, '/^select [`"]?id[`"]? from [`"]?'.$table.'[`"]? /i', static function () use (&$batches): void {
            if (2 === ++$batches) {
                throw new \RuntimeException('interrupted');
            }
        });

        try {
            $manager->abandonAdoption($table, 1);
            $this->fail('The abandon must be interrupted.');
        } catch (\RuntimeException $runtimeException) {
            $this->assertStringStartsWith('interrupted', $runtimeException->getMessage());
        } finally {
            HookedStatement::detach($pdo);
        }

        $rows = $this->rows(Author::class);
        $this->assertSame([$chained[0], $chained[1], $before[2]], \array_slice($rows, 0, 3));
        $this->assertTrue($manager->hasAdoptionInProgress($table));
        $report = $this->verify(Author::class);
        $this->assertTrue($report->isValid(), (string) json_encode($report->toArray()));
        $this->assertSame(1, $report->entriesBeforeActivation);

        // and it goes on when it runs again
        $this->assertSame(2, $manager->abandonAdoption($table, 1));
        $this->assertFalse($manager->hasAdoptionInProgress($table));
        $this->assertSame($before, $this->rows(Author::class));
        $this->assertNull($manager->abandonAdoption($table, 1));

        // in batches of any size
        $this->assertSame([3, \count($before) - 3], $manager->adopt($table, 2));
        $this->connection()->table($this->configuration()->getChainTableName())->where('audit_table', '=', $table)->update(['adoption' => $before[2]['id']]);
        // each batch unchained by a range of ids: its statement binds two values whatever the size of the batch
        $statements = [];
        HookedStatement::attach($pdo, '/^update [`"]?'.$table.'[`"]? set [`"]?hash[`"]? = /i', static function (string $sql) use (&$statements): void {
            $statements[] = mb_substr_count($sql, '?');
        });

        try {
            $this->assertSame(3, $manager->abandonAdoption($table, 2));
        } finally {
            HookedStatement::detach($pdo);
        }

        // the values set, then those of the range
        $this->assertSame([4, 4], $statements);
        $this->assertCount(\count($before) - 3, array_filter($this->rows(Author::class), static fn (array $row): bool => null !== $row['hash']), 'The entries since the activation are left chained.');

        try {
            $manager->abandonAdoption($table, 0);
            $this->fail('A batch size of 0 must be refused.');
        } catch (\LogicException $logicException) {
            $this->assertSame('The batch size must be at least 1.', $logicException->getMessage());
        }
    }

    #[DataProvider('provideAnAdoptionStopsOnceAnAbandonUnchainedItsEntriesCases')]
    public function testAnAdoptionStopsOnceAnAbandonUnchainedItsEntries(int $check, int $unchained): void
    {
        $this->rebuild(seed: false);
        foreach (['PT3M', 'PT2M', 'PT1M'] as $age) {
            $this->insertUnchainedEntry(Author::class, $age);
        }

        $this->writeBlog();
        $table = $this->auditTable(Author::class);
        $before = $this->rows(Author::class);
        $connection = $this->connection();
        $pdo = $connection->getPdo();
        $checks = 0;

        // an abandon by another process unchains the last old entry committed chained, the adoption still recorded
        HookedStatement::attach($pdo, '/^select [`"]?hash[`"]? from [`"]?'.$table.'[`"]? where [`"]?id[`"]? <= \? order by [`"]?id[`"]? desc/i', static function () use (&$checks, $check, $unchained, $before, $table, $connection): void {
            if ($check === ++$checks) {
                $connection->table($table)->where('id', '=', $before[$unchained]['id'])->update(['hash' => null, 'previous_hash' => null]);
            }
        });

        try {
            new IntegrityManager($this->provider)->adopt($table, 2);
            $this->fail('An adoption whose entries were unchained must stop.');
        } catch (\LogicException $logicException) {
            $this->assertSame(\sprintf('The old entries of "%s" chained by this adoption were unchained by another process (an abandon): run audit:verify.', $table), $logicException->getMessage());
        } finally {
            HookedStatement::detach($pdo);
        }

        $this->assertSame($check, $checks);
        $rows = $this->rows(Author::class);
        $this->assertSame(1 === $unchained ? [false, false, true] : [false, false, false], \array_map(static fn (array $row): bool => null === $row['hash'], \array_slice($rows, 0, 3)), 'The batch, or the link, is rolled back.');
        $this->assertSame(\array_slice($before, 3), \array_slice($rows, 3));
    }

    /**
     * The abandon is committed by another connection once the batch, or the link, has read: a check that read the
     * snapshot of its transaction (MySQL and MariaDB in REPEATABLE READ) would miss it.
     */
    #[DataProvider('provideAnAdoptionStopsOnceAnAbandonUnchainedItsEntriesCases')]
    public function testAnAdoptionStopsOnceAnAbandonCommittedByAnotherConnectionUnchainedItsEntries(int $check, int $unchained): void
    {
        if ('sqlite' === $this->connection()->getDriverName()) {
            $this->markTestSkipped('Another SQLite connection waits for the write lock of the batch.');
        }

        $this->rebuild(seed: false);
        $connection = $this->connection();
        // a MariaDB server is also reached by the mysql driver
        if ($connection instanceof MySqlConnection && $connection->isMaria()) {
            // as chained tables need it there (in REPEATABLE READ, MariaDB refuses the locking read: error 1020)
            $connection->statement('SET SESSION TRANSACTION ISOLATION LEVEL READ COMMITTED');
        }

        foreach (['PT3M', 'PT2M', 'PT1M'] as $age) {
            $this->insertUnchainedEntry(Author::class, $age);
        }

        $this->writeBlog();
        $table = $this->auditTable(Author::class);
        $before = $this->rows(Author::class);
        $other = new Manager();
        $other->addConnection($this->buildConnectionConfig());
        $otherConnection = $other->getConnection();
        $pdo = $this->connection()->getPdo();
        $checks = 0;

        HookedStatement::attach($pdo, '/^select [`"]?hash[`"]? from [`"]?'.$table.'[`"]? where [`"]?id[`"]? <= \? order by [`"]?id[`"]? desc/i', static function () use (&$checks, $check, $unchained, $before, $table, $otherConnection): void {
            if ($check === ++$checks) {
                $otherConnection->table($table)->where('id', '=', $before[$unchained]['id'])->update(['hash' => null, 'previous_hash' => null]);
            }
        });

        try {
            new IntegrityManager($this->provider)->adopt($table, 2);
            $this->fail('An adoption whose entries were unchained must stop.');
        } catch (\LogicException $logicException) {
            $this->assertSame(\sprintf('The old entries of "%s" chained by this adoption were unchained by another process (an abandon): run audit:verify.', $table), $logicException->getMessage());
        } finally {
            HookedStatement::detach($pdo);
            $otherConnection->disconnect();
        }

        $this->assertSame($check, $checks);
        $rows = $this->rows(Author::class);
        // the entry unchained by the other connection stays so
        $this->assertSame([false, 1 === $unchained, true], \array_map(static fn (array $row): bool => null === $row['hash'], \array_slice($rows, 0, 3)), 'The batch, or the link, is rolled back.');
    }

    /**
     * @return iterable<string, array{int, int}>
     */
    public static function provideAnAdoptionStopsOnceAnAbandonUnchainedItsEntriesCases(): iterable
    {
        // the check of the second batch (of the third old entry), after the first one, of two, was committed
        yield 'between two batches' => [2, 1];

        // the check of the link, once the old entries are chained
        yield 'before the link' => [3, 2];
    }

    public function testAnEntryChainedWhileTheAdoptionChecksTheChainIsLinked(): void
    {
        $this->rebuild(seed: false);
        $this->insertUnchainedEntry(Author::class, 'PT2M');
        $this->insertUnchainedEntry(Author::class, 'PT1M');
        $table = $this->auditTable(Author::class);
        $chain = $this->configuration()->getChainTableName();
        $pdo = $this->connection()->getPdo();
        $reads = 0;

        // the first entry since the activation, committed once the start of the chain is read, before the head
        HookedStatement::attach($pdo, '/^select [`"]?hash[`"]? from [`"]?'.$chain.'[`"]? /i', static function () use (&$reads, $pdo): void {
            if (1 === ++$reads) {
                HookedStatement::detach($pdo);
                $author = new Author();
                $author->fullname = 'John';
                $author->email = 'john@example.com';
                $author->save();
            }
        });

        try {
            $this->assertSame([2, 1], new IntegrityManager($this->provider)->adopt($table));
        } finally {
            HookedStatement::detach($pdo);
        }

        $report = $this->verify(Author::class);
        $this->assertTrue($report->isValid(), (string) json_encode($report->toArray()));
        $this->assertSame(3, $report->entries);
    }

    public function testAnEntryChainedOnceTheAdoptionReadTheHeadIsLeftToTheLink(): void
    {
        $this->rebuild(seed: false);
        $this->insertUnchainedEntry(Author::class, 'PT2M');
        $this->insertUnchainedEntry(Author::class, 'PT1M');
        $table = $this->auditTable(Author::class);
        $chain = $this->configuration()->getChainTableName();
        $connection = $this->connection();
        $pdo = $connection->getPdo();
        $headRead = false;
        $saved = false;

        // the first entry since the activation, committed once the head (at the genesis) is read: the checks before the
        // adoption do not look for it, the link, with the head locked, does
        HookedStatement::attach($pdo, '/^select (min\([`"]?id[`"]?\) as [`"]?aggregate[`"]?|[`"]?hash[`"]?) from /i', static function (string $sql) use (&$headRead, &$saved, $chain, $connection, $pdo): void {
            if (str_contains($sql, $chain)) {
                $headRead = true;
            } elseif ($headRead && !$saved && str_starts_with(mb_strtolower($sql), 'select min') && 0 === $connection->transactionLevel()) {
                $saved = true;
                HookedStatement::detach($pdo);
                $author = new Author();
                $author->fullname = 'John';
                $author->email = 'john@example.com';
                $author->save();
            }
        });

        try {
            $result = new IntegrityManager($this->provider)->adopt($table);
        } finally {
            HookedStatement::detach($pdo);
        }

        $this->assertFalse($saved, 'The start of the chain is not read again once the head is at the genesis.');
        $this->assertSame([2, 0], $result);
        $this->assertTrue($this->verify(Author::class)->isValid());
    }

    public function testAnAdoptionBatchTakesTheWriteLockBeforeItReadsOnSqlite(): void
    {
        if ('sqlite' !== $this->connection()->getDriverName()) {
            $this->markTestSkipped('SQLite only: the other databases lock rows.');
        }

        $this->rebuild(seed: false);
        $this->insertUnchainedEntry(Author::class, 'PT2M');
        $this->insertUnchainedEntry(Author::class, 'PT1M');
        $this->writeBlog();
        $table = $this->auditTable(Author::class);
        $pdo = $this->connection()->getPdo();
        $statements = [];
        HookedStatement::attach($pdo, '/./', static function (string $sql) use (&$statements): void {
            $statements[] = $sql;
        });

        try {
            new IntegrityManager($this->provider)->adopt($table, 1);
        } finally {
            HookedStatement::detach($pdo);
        }

        $locks = array_keys(array_filter($statements, static fn (string $sql): bool => 1 === preg_match('/^update [`"]?\w+[`"]? set [`"]?adoption[`"]? = adoption /i', $sql)));
        $this->assertCount(3, $locks, 'One per batch: two of one entry, then an empty one.');
        foreach ($locks as $position) {
            $this->assertMatchesRegularExpression('/^select \* from [`"]?'.$table.'[`"]? where [`"]?id[`"]? > \? and [`"]?id[`"]? <= \?/i', $statements[$position + 1] ?? '');
        }
    }

    #[DataProvider('provideACheckpointWrittenDuringTheAdoptionStopsItCases')]
    public function testACheckpointWrittenDuringTheAdoptionStopsIt(bool $beforeTheLink): void
    {
        $this->rebuild(seed: false);
        if (!$this->connection() instanceof SQLiteConnection) {
            $this->markTestSkipped('The other process is played by an SQLite trigger.');
        }

        $this->insertUnchainedEntry(Author::class);
        $this->writeBlog();
        $table = $this->auditTable(Author::class);
        [$old] = $this->rows(Author::class);
        // a seal written by another process, once the adoption is recorded (with the head locked), or before it
        $this->connection()->statement(\sprintf(
            "CREATE TRIGGER other_seal AFTER UPDATE %s ON %s%s BEGIN INSERT INTO %s (audit_table, kind, entry_id, entry_hash, data, created_at) VALUES ('%s', 'seal', 1, '%s', '{}', '2026-12-18 00:00:00'); END",
            $beforeTheLink ? 'OF hash' : '',
            $beforeTheLink ? $table : $this->configuration()->getChainTableName(),
            $beforeTheLink ? ' WHEN NEW.id = '.$old['id'] : '',
            $this->configuration()->getCheckpointTableName(),
            $table,
            str_repeat('f', 64),
        ));

        try {
            new IntegrityManager($this->provider)->adopt($table);
            $this->fail('A checkpoint written during the adoption must stop it.');
        } catch (\LogicException $logicException) {
            $this->assertStringContainsString('has checkpoints', $logicException->getMessage());
        }

        if ($beforeTheLink) {
            $this->assertSame((int) $old['id'], $this->adoption(Author::class), 'the adoption is left to finish');
            $this->assertNotNull($this->rows(Author::class)[0]['hash']);
        } else {
            $this->assertNull($this->adoption(Author::class));
            $this->assertNull($this->rows(Author::class)[0]['hash'], 'nothing is written');
        }
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function provideACheckpointWrittenDuringTheAdoptionStopsItCases(): iterable
    {
        yield 'before the adoption is recorded' => [false];

        yield 'before the link' => [true];
    }

    public function testTheLegacyColumnsOfTheOldEntriesAreChained(): void
    {
        $this->rebuild(seed: false);
        $table = $this->auditTable(Author::class);
        $this->connection()->getSchemaBuilder()->table($table, static function (Blueprint $blueprint): void {
            $blueprint->string('ip', 45)->nullable();
        });
        $this->insertUnchainedEntry(Author::class);
        $this->connection()->table($table)->update(['schema_version' => 1, 'ip' => '1.2.3.4']);
        $this->writeBlog();

        new IntegrityManager($this->provider)->adopt($table);
        $this->assertTrue($this->verify(Author::class)->isValid());

        $this->connection()->table($table)->where('id', '=', $this->rows(Author::class)[0]['id'])->update(['ip' => '5.6.7.8']);
        $this->assertFalse($this->verify(Author::class)->isValid(), 'a legacy column is covered by the hash');
    }

    public function testAdoptionRefusesAnInvalidBatchSize(): void
    {
        $this->expectException(\LogicException::class);

        new IntegrityManager($this->provider)->adopt($this->auditTable(Author::class), 0);
    }

    public function testAForgedCheckpointIsFound(): void
    {
        $seal = new IntegrityManager($this->provider)->seal($this->auditTable(Author::class));
        $this->assertInstanceOf(Checkpoint::class, $seal);
        $this->connection()->update(\sprintf('UPDATE %s SET entry_id = ? WHERE id = ?', $this->configuration()->getCheckpointTableName()), [1, $seal->id]);

        $findings = \array_map(static fn (Violation $violation): ViolationKind => $violation->kind, $this->verify(Author::class)->getViolations());
        $this->assertContains(ViolationKind::InvalidSignature, $findings);
    }

    public function testARedactionIsToldFromATampering(): void
    {
        $row = $this->rows(Author::class)[0];
        $this->connection()->update(\sprintf('UPDATE %s SET blame = NULL, blame_id = NULL WHERE id = ?', $this->auditTable(Author::class)), [$row['id']]);
        $this->assertFalse($this->verify(Author::class)->isValid());

        $checkpoint = new IntegrityManager($this->provider)->recordRedaction($this->auditTable(Author::class), (int) $row['id']);

        $this->assertSame(CheckpointKind::Redaction, $checkpoint->kind);
        $this->assertSame($row['hash'], $checkpoint->entryHash);
        $report = $this->verify(Author::class);
        $this->assertTrue($report->isValid());
        $this->assertSame(1, $report->redactedEntries);
    }

    public function testARedactionOfAnUnknownEntryIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new IntegrityManager($this->provider)->recordRedaction($this->auditTable(Author::class), 404);
    }

    public function testRetentionDeletesTheStartOfTheChainOnly(): void
    {
        $this->rebuild(seed: false);
        $this->dispatchEntry(Author::class, 'older', 'P40D');
        $this->dispatchEntry(Author::class, 'old', 'P35D');
        $this->dispatchEntry(Author::class, 'kept', 'P1D');
        $this->dispatchEntry(Author::class, 'late', 'P50D'); // written after, with an older date: it stays
        $pruner = new RetentionPruner($this->provider);

        $statements = $pruner->pruneEntity(Author::class, null, $pruner->now()->sub(new \DateInterval('P30D')));

        $this->assertNotEmpty($statements);
        $this->assertSame(['kept', 'late'], $this->objectIds(Author::class));
        $checkpoints = new IntegrityManager($this->provider)->getCheckpoints($this->auditTable(Author::class));
        $this->assertCount(1, $checkpoints);
        $this->assertSame(CheckpointKind::Prune, $checkpoints[0]->kind);
        $this->assertSame(2, $checkpoints[0]->data['deleted']);
        $this->assertSame((int) $this->rows(Author::class)[0]['id'], $checkpoints[0]->entryId);
        $this->assertIsString($checkpoints[0]->data['condition']);
        $this->assertStringContainsString('created_at', $checkpoints[0]->data['condition']);

        $report = $this->verify(Author::class);
        $this->assertTrue($report->isValid(), json_encode($report->toArray()));
        $this->assertSame(2, $report->entries);
    }

    public function testRetentionWhoseCheckpointIsNotPublishedPrunesTheRootIndexToo(): void
    {
        $this->entityOptions = [Comment::class => ['roots' => ['post']]];
        $this->rebuild(seed: false);
        $this->dispatchEntry(Comment::class, 'old', 'P40D');
        $this->dispatchEntry(Comment::class, 'kept', 'P1D');
        $index = $this->configuration()->getRootIndexTableName();
        // the row of an entry that the prune deletes
        $this->connection()->table($index)->insert(['root_class' => Post::class, 'root_id' => '1', 'root_path' => 'post', 'audit_table' => $this->auditTable(Comment::class), 'object_id' => 'gone', 'transaction_id' => 'tx-gone', 'created_at' => '2026-01-01 00:00:00']);
        $failure = new \RuntimeException('Unreachable storage.');
        $this->provider->getAuditor()->getEventDispatcher()->addListener(CheckpointCreatedEvent::class, static function () use ($failure): never {
            throw $failure;
        });
        $pruner = new RetentionPruner($this->provider);

        try {
            $pruner->pruneEntity(Comment::class, null, $pruner->now()->sub(new \DateInterval('P30D')));
            $this->fail('The failure of the listener is reported.');
        } catch (CheckpointDispatchException $checkpointDispatchException) {
            $this->assertSame($failure, $checkpointDispatchException->getPrevious());
            $this->assertCount(2, $checkpointDispatchException->statements, 'The entries, then the index rows.');
            $this->assertStringContainsString($this->auditTable(Comment::class), $checkpointDispatchException->statements[0]);
            $this->assertStringContainsString($index, $checkpointDispatchException->statements[1]);
        }

        $this->assertSame(['kept'], $this->objectIds(Comment::class));
        $this->assertSame(0, $this->connection()->table($index)->count());
        $this->assertCount(1, new IntegrityManager($this->provider)->getCheckpoints($this->auditTable(Comment::class)), 'The prune checkpoint is stored.');
    }

    public function testRetentionByCountKeepsTheChainVerifiable(): void
    {
        $this->rebuild(seed: false);
        foreach (['a' => 'P5D', 'b' => 'P4D', 'c' => 'P3D', 'd' => 'P2D'] as $objectId => $age) {
            $this->dispatchEntry(Author::class, $objectId, $age);
        }

        new RetentionPruner($this->provider)->pruneEntity(Author::class, new RetentionPolicy(maxEntries: 2), null);

        $this->assertSame(['c', 'd'], $this->objectIds(Author::class));
        $this->assertTrue($this->verify(Author::class)->isValid());
    }

    public function testRetentionOfTheWholeTableKeepsTheChainGoing(): void
    {
        $this->rebuild(seed: false);
        $this->dispatchEntry(Author::class, 'a', 'P40D');
        $this->dispatchEntry(Author::class, 'b', 'P35D');
        $pruner = new RetentionPruner($this->provider);
        $pruner->pruneEntity(Author::class, null, $pruner->now()->sub(new \DateInterval('P30D')));
        $this->assertSame([], $this->objectIds(Author::class));
        $this->assertTrue($this->verify(Author::class)->isValid());

        $this->dispatchEntry(Author::class, 'c', 'PT1M');

        $checkpoints = new IntegrityManager($this->provider)->getCheckpoints($this->auditTable(Author::class));
        $this->assertNull($checkpoints[0]->entryId);
        $this->assertTrue($this->verify(Author::class)->isValid());
    }

    public function testRetentionOfEntriesWrittenBeforeTheChainNeedsNoCheckpoint(): void
    {
        $this->rebuild(seed: false);
        $this->insertUnchainedEntry(Author::class, 'P40D');
        $this->dispatchEntry(Author::class, 'kept', 'P1D');
        $pruner = new RetentionPruner($this->provider);

        $pruner->pruneEntity(Author::class, null, $pruner->now()->sub(new \DateInterval('P30D')));

        $this->assertSame(['kept'], $this->objectIds(Author::class));
        $this->assertSame([], new IntegrityManager($this->provider)->getCheckpoints($this->auditTable(Author::class)));
        $this->assertTrue($this->verify(Author::class)->isValid());
    }

    public function testADryRunOfTheRetentionDeletesNothing(): void
    {
        $this->rebuild(seed: false);
        $this->dispatchEntry(Author::class, 'old', 'P40D');
        $pruner = new RetentionPruner($this->provider);

        $statements = $pruner->pruneEntity(Author::class, null, $pruner->now()->sub(new \DateInterval('P30D')), true);

        $this->assertCount(1, $statements);
        $this->assertMatchesRegularExpression('/^delete from/i', $statements[0]);
        $this->assertSame(['old'], $this->objectIds(Author::class));
        $this->assertSame([], new IntegrityManager($this->provider)->getCheckpoints($this->auditTable(Author::class)));
    }

    /**
     * @param list<string> $ages
     */
    #[DataProvider('provideADryRunShowsTheStatementsOfTheRunCases')]
    public function testADryRunShowsTheStatementsOfTheRun(array $ages): void
    {
        $this->rebuild(seed: false);
        foreach ($ages as $i => $age) {
            $this->dispatchEntry(Author::class, 'entry'.$i, $age);
        }

        $pruner = new RetentionPruner($this->provider);
        $cutoff = $pruner->now()->sub(new \DateInterval('P30D'));

        $dryRun = $pruner->pruneEntity(Author::class, null, $cutoff, true);
        $this->assertNotSame([], $dryRun);
        $this->assertSame($pruner->pruneEntity(Author::class, null, $cutoff), $dryRun);

        // nothing left to delete
        $this->assertSame([], $pruner->pruneEntity(Author::class, null, $cutoff, true));
    }

    /**
     * @return iterable<string, array{list<string>}>
     */
    public static function provideADryRunShowsTheStatementsOfTheRunCases(): iterable
    {
        yield 'the start of the chain' => [['P40D', 'P35D', 'P1D']];

        yield 'the whole table' => [['P40D', 'P35D']];
    }

    public function testSnapshotsAreChained(): void
    {
        $this->rebuild(seed: false);
        $this->provider->getAuditor()->getConfiguration()->disable();
        foreach (['a', 'b', 'c'] as $name) {
            $author = new Author();
            $author->fullname = $name;
            $author->email = $name.'@example.com';
            $author->save();
        }

        $this->provider->getAuditor()->getConfiguration()->enable();

        $result = new Snapshotter($this->provider)->snapshot(Author::class, 2);

        $this->assertSame(3, $result->snapshotted);
        $report = $this->verify(Author::class);
        $this->assertTrue($report->isValid());
        $this->assertSame(3, $report->entries);
    }

    public function testASnapshotRefusedByTheConfigurationLeavesNoBuffer(): void
    {
        $this->rebuild(seed: false);
        $this->provider->getAuditor()->getConfiguration()->disable();
        $author = new Author();
        $author->fullname = 'a';
        $author->email = 'a@example.com';
        $author->save();
        $this->provider->getAuditor()->getConfiguration()->enable();
        $this->configuration()->setEntities([
            Author::class => ['enabled' => true],
            Comment::class => ['enabled' => true],
            // a model of the same table
            SharedComment::class => ['enabled' => true, 'integrity' => false],
        ]);

        try {
            new Snapshotter($this->provider)->snapshot(Author::class, 2);
            $this->fail('The snapshot should be refused.');
        } catch (InvalidArgumentException $exception) {
            $this->assertStringContainsString('share the audit table', $exception->getMessage());
        }

        $this->assertNull($this->provider->useInsertBuffer(null), 'The buffer of the snapshot is not left installed.');
    }

    public function testChainedTablesOfUnknownModelsAreRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new IntegrityManager($this->provider)->getChainedTables([\stdClass::class]);
    }

    /**
     * An audit table stored on another connection than its model would be written outside of the audited
     * transaction: its entries are refused, in a transaction of the model connection and in auto-commit mode, also
     * while that other connection has a transaction of its own open (it would commit them apart).
     */
    #[DataProvider('provideEntriesStoredOnAnotherConnectionAreRefusedCases')]
    public function testEntriesStoredOnAnotherConnectionAreRefused(bool $inTransaction, int|string $batchSize, string $exception, bool $otherTransaction = false): void
    {
        $this->rebuild(['batch_size' => $batchSize]);
        $other = new Manager();
        $other->addConnection($this->buildConnectionConfig());
        $this->provider->registerStorageService(new StorageService('other', $other->getConnection()));
        $this->provider->getConfiguration()->setStorageMapper(
            static fn (string $entity, array $services): StorageService => $services[Tag::class === $entity ? 'other' : 'default']
        );
        new SchemaManager($this->provider)->updateAuditSchema();

        // buffered: reported as it is when the transaction is committed; written alone: by the auditor
        $this->expectException($exception);
        $this->expectExceptionMessage('store the audit table on the connection of the model it audits');

        $tag = new Tag();
        $tag->title = 'elsewhere';
        if ($otherTransaction) {
            $other->getConnection()->beginTransaction();
        }

        try {
            if ($inTransaction) {
                $this->connection()->transaction(static fn (): bool => $tag->save());
            } else {
                $tag->save();
            }
        } finally {
            if ($otherTransaction) {
                $other->getConnection()->rollBack();
            }
        }
    }

    /**
     * @return iterable<string, array{0: bool, 1: int|string, 2: class-string<\Throwable>, 3?: bool}>
     */
    public static function provideEntriesStoredOnAnotherConnectionAreRefusedCases(): iterable
    {
        yield 'transaction' => [true, 'auto', \LogicException::class];

        yield 'auto-commit' => [false, 'auto', \LogicException::class];

        yield 'transaction, one INSERT per entry' => [true, 0, ProviderException::class];

        yield 'auto-commit, one INSERT per entry' => [false, 0, ProviderException::class];

        yield 'transaction, another transaction open' => [true, 'auto', \LogicException::class, true];

        yield 'auto-commit, one INSERT per entry, another transaction open' => [false, 0, ProviderException::class, true];
    }

    private static function keyPair(): KeyPair
    {
        return self::$keyPair ??= KeyPair::generate();
    }

    private function createAndInitEloquentProvider(): void
    {
        $this->provider = $this->createEloquentProvider($this->createProviderConfiguration($this->options + [
            'integrity_signing_key' => self::keyPair()->secretKey,
        ]));
    }

    private function configureEntities(): void
    {
        $entities = [];
        foreach ([Author::class, Post::class, Comment::class, Tag::class] as $entity) {
            $entities[$entity] = ['enabled' => true] + ($this->entityOptions[$entity] ?? []);
        }

        $this->provider->getConfiguration()->setEntities($entities);
    }

    /**
     * Builds the provider, the schema and the seeded entries again with other options; without the seeded entries
     * when $seed is false.
     *
     * @param array<string, mixed> $options
     */
    private function rebuild(array $options = [], bool $seed = true): void
    {
        $this->options = $options + $this->options;
        $this->tearDown();
        if ($seed) {
            $this->setUp();

            return;
        }

        $this->setUpWithoutEntities();
    }

    private function setUpWithoutEntities(): void
    {
        $capsule = new Manager();
        $capsule->addConnection($this->buildConnectionConfig());
        $capsule->setAsGlobal();
        $capsule->bootEloquent();
        $dispatcher = new Dispatcher();
        Model::setEventDispatcher($dispatcher);
        Manager::connection()->setEventDispatcher($dispatcher);
        $this->createAndInitEloquentProvider();
        $this->configureEntities();
        $this->setupEntitySchemas();
        $this->setupAuditSchemas();
    }

    /**
     * Writes a few more changes: updates, a transaction of two changes, attachments and a removal.
     */
    /**
     * @return array{IntegrityManager, Checkpoint, FakeTimestampAuthority}
     */
    private function timestampedSeal(): array
    {
        $authority = new FakeTimestampAuthority('mine');
        $this->rebuild(['integrity_timestamp_authorities' => [$authority]]);
        $manager = new IntegrityManager($this->provider);
        $seal = $manager->seal($this->auditTable(Author::class));
        $this->assertInstanceOf(Checkpoint::class, $seal);

        return [$manager, $seal, $authority];
    }

    private function writeTimestamps(Checkpoint $checkpoint, ?string $column): void
    {
        $this->connection()->table($this->configuration()->getCheckpointTableName())->where('id', '=', $checkpoint->id)->update(['timestamps' => $column]);
    }

    /**
     * Timestamps $checkpoint as IntegrityManager::timestamp() does, once it has read it.
     */
    private function addTimestamp(IntegrityManager $manager, Checkpoint $checkpoint, FakeTimestampAuthority $authority): void
    {
        new \ReflectionMethod(IntegrityManager::class, 'addTimestamp')->invoke($manager, $this->connection(), $checkpoint, $authority);
    }

    private function writeBlog(): void
    {
        $author = new Author();
        $author->fullname = 'Jane';
        $author->email = 'jane@example.com';
        $author->save();

        $this->connection()->transaction(static function () use ($author): void {
            $author->fullname = 'Jane Doe';
            $author->save();
            $post = new Post();
            $post->title = 'Another post';
            $post->body = 'Body';
            $post->author_id = $author->getKey();
            $post->save();
            $tag = new Tag();
            $tag->title = 'laravel';
            $tag->save();
            $post->tags()->attach($tag->getKey());
            $comment = new Comment();
            $comment->body = 'Nice';
            $comment->author = 'Chuck';
            $comment->post_id = $post->getKey();
            $comment->save();
        });

        $author->delete();
    }

    private function dispatchEntry(string $entity, string $objectId, string $age): void
    {
        $createdAt = new \DateTimeImmutable('now', new \DateTimeZone($this->provider->getAuditor()->getConfiguration()->timezone))->sub(new \DateInterval($age));
        $this->provider->getAuditor()->getEventDispatcher()->dispatch(new LifecycleEvent([
            'entity' => $entity,
            'table' => $this->auditTable($entity),
            'schema_version' => 2,
            'type' => 'update',
            'object_id' => $objectId,
            'discriminator' => null,
            'transaction_id' => (string) new Ulid(),
            'diffs' => '{"source":{"id":"'.$objectId.'"},"changes":{"name":{"old":null,"new":"é/ü"}}}',
            'extra_data' => null,
            'blame_id' => '1',
            'blame' => '{"username":"dark.vador","user_fqdn":null,"user_firewall":"main","ip":"1.2.3.4"}',
            'created_at' => $createdAt->format('Y-m-d H:i:s.u'),
        ]));
    }

    private function insertUnchainedEntry(string $entity, string $age = 'PT1M'): void
    {
        $createdAt = new \DateTimeImmutable('now', new \DateTimeZone($this->provider->getAuditor()->getConfiguration()->timezone))->sub(new \DateInterval($age));
        $this->connection()->table($this->auditTable($entity))->insert([
            'schema_version' => 2,
            'type' => 'update',
            'object_id' => 'unchained',
            'diffs' => '{}',
            'created_at' => $createdAt->format('Y-m-d H:i:s'),
        ]);
    }

    /**
     * Rewrites every entry of the table with $change and links them again, head included.
     *
     * @param callable(array<string, mixed>): array<string, mixed> $change
     */
    private function rewriteChain(string $entity, callable $change): void
    {
        $previous = EntryHasher::GENESIS;
        foreach ($this->rows($entity) as $row) {
            $row = $change($row);
            $hash = EntryHasher::hash($row, $previous);
            $this->connection()->table($this->auditTable($entity))->where('id', '=', $row['id'])->update(['blame_id' => $row['blame_id'], 'hash' => $hash, 'previous_hash' => $previous]);
            $previous = $hash;
        }

        $this->connection()->table($this->configuration()->getChainTableName())->where('audit_table', '=', $this->auditTable($entity))->update(['hash' => $previous]);
    }

    private function verify(string $entity): IntegrityReport
    {
        return new IntegrityManager($this->provider)->verify($this->auditTable($entity));
    }

    /**
     * @param list<array{ViolationKind, ?int}> $expected
     */
    private function assertFindings(array $expected, IntegrityReport $report): void
    {
        $this->assertSame(
            $expected,
            \array_map(static fn (Violation $violation): array => [$violation->kind, $violation->entryId], $report->getViolations()),
        );
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function rows(string $entity): array
    {
        $rows = [];
        foreach ($this->connection()->table($this->auditTable($entity))->orderBy('id')->get() as $row) {
            $rows[] = \array_map(static fn (mixed $value): mixed => \is_string($value) ? mb_rtrim($value) : $value, array_change_key_case((array) $row));
        }

        return $rows;
    }

    /**
     * @return list<string>
     */
    private function objectIds(string $entity): array
    {
        return \array_map(\strval(...), $this->connection()->table($this->auditTable($entity))->orderBy('id')->pluck('object_id')->all());
    }

    /**
     * @return list<string>
     */
    private function columns(string $entity): array
    {
        return \array_map(mb_strtolower(...), $this->connection()->getSchemaBuilder()->getColumnListing($this->auditTable($entity)));
    }

    private function adoption(string $entity): ?int
    {
        $adoption = $this->connection()->table($this->configuration()->getChainTableName())->where('audit_table', '=', $this->auditTable($entity))->value('adoption');

        return is_numeric($adoption) ? (int) $adoption : null;
    }

    private function head(string $entity): ?string
    {
        if (!$this->connection()->getSchemaBuilder()->hasTable($this->configuration()->getChainTableName())) {
            return null;
        }

        $head = $this->connection()->table($this->configuration()->getChainTableName())->where('audit_table', '=', $this->auditTable($entity))->value('hash');

        return \is_string($head) ? mb_trim($head) : null;
    }

    private function auditTable(string $entity): string
    {
        return new SchemaManager($this->provider)->getAuditTableName($entity);
    }

    private function configuration(): Configuration
    {
        $configuration = $this->provider->getConfiguration();
        $this->assertInstanceOf(Configuration::class, $configuration);

        return $configuration;
    }

    private function connection(): Connection
    {
        $connection = Manager::connection();
        $this->assertInstanceOf(Connection::class, $connection);

        return $connection;
    }
}
