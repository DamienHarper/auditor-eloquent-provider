<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Eloquent\Tests\Persistence\Integrity;

use DH\Auditor\Provider\Eloquent\Persistence\Integrity\IntegrityManager;
use DH\Auditor\Provider\Eloquent\Persistence\Schema\SchemaManager;
use DH\Auditor\Provider\Eloquent\Tests\Fixtures\Model\Author;
use DH\Auditor\Provider\Eloquent\Tests\Fixtures\Model\Post;
use DH\Auditor\Provider\Eloquent\Tests\Traits\Schema\BlogSchemaSetupTrait;
use Illuminate\Database\Capsule\Manager;
use Illuminate\Database\SQLiteConnection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;

/**
 * Processes writing to the same chained audit tables at once: the head locks keep one chain per table, without
 * deadlock. Needs a database server or an SQLite file (DATABASE_URL).
 *
 * @internal
 */
#[Small]
final class ConcurrentWritesTest extends TestCase
{
    use BlogSchemaSetupTrait;

    private const int PROCESSES = 4;

    private const int ITERATIONS = 25;

    #[DataProvider('provideConcurrentWritersKeepTheChainsWholeCases')]
    public function testConcurrentWritersKeepTheChainsWhole(string $batchSize): void
    {
        $connection = Manager::connection();
        if (false === getenv('DATABASE_URL') || ($connection instanceof SQLiteConnection && ':memory:' === $connection->getDatabaseName())) {
            $this->markTestSkipped('Concurrent writers need a database server or an SQLite file (DATABASE_URL).');
        }

        $processes = [];
        for ($i = 1; $i <= self::PROCESSES; ++$i) {
            $command = [PHP_BINARY, __DIR__.'/../../Fixtures/Integrity/concurrent-writer.php', (string) self::ITERATIONS, $batchSize, (string) $i];
            $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, ['DATABASE_URL' => (string) getenv('DATABASE_URL')] + getenv());
            $this->assertIsResource($process);
            $processes[$i] = [$process, $pipes];
        }

        foreach ($processes as [$process, $pipes]) {
            $output = stream_get_contents($pipes[1]).stream_get_contents($pipes[2]);
            $this->assertSame(0, proc_close($process), $output);
        }

        $manager = new IntegrityManager($this->provider);
        foreach ([Author::class, Post::class] as $entity) {
            $report = $manager->verify(new SchemaManager($this->provider)->getAuditTableName($entity));
            $this->assertTrue($report->isValid(), json_encode($report->toArray(), JSON_THROW_ON_ERROR));
            $this->assertSame(self::PROCESSES * self::ITERATIONS, $report->entries);
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideConcurrentWritersKeepTheChainsWholeCases(): iterable
    {
        yield 'one INSERT per entry' => ['0'];

        yield 'multi-row INSERT' => ['auto'];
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

    private function setupEntities(): void {}
}
