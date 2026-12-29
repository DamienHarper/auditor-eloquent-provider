<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Eloquent\Tests\Traits\Schema;

use DH\Auditor\Provider\Eloquent\EloquentProvider;
use DH\Auditor\Provider\Eloquent\Persistence\Schema\SchemaManager;
use DH\Auditor\Provider\Eloquent\Tests\Traits\EloquentProviderTrait;
use Illuminate\Database\Capsule\Manager;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Events\Dispatcher;

trait SchemaSetupTrait
{
    use EloquentProviderTrait;

    private EloquentProvider $provider;

    protected function setUp(): void
    {
        parent::setUp();

        // Fresh Capsule for each test — connection config driven by DATABASE_URL env var
        $capsule = new Manager();
        $capsule->addConnection($this->buildConnectionConfig());
        $capsule->setAsGlobal();
        $capsule->bootEloquent();

        // Ensure a fresh event dispatcher shared by both Eloquent models AND the DB connection.
        // Both must use the same dispatcher so that TransactionCommitted DB events reach our
        // EloquentSubscriber (which registers on the Model dispatcher).
        $dispatcher = new Dispatcher();
        Model::setEventDispatcher($dispatcher);
        Manager::connection()->setEventDispatcher($dispatcher);

        // Provider with one connection for both auditing and storage
        $this->createAndInitEloquentProvider();

        // Declare audited entities
        $this->configureEntities();

        // Create entity tables and audit tables
        $this->setupEntitySchemas();
        $this->setupAuditSchemas();

        // Seed data
        $this->setupEntities();
    }

    protected function tearDown(): void
    {
        parent::tearDown();

        // Drop all tables to avoid cross-test pollution.
        // Works for both SQLite :memory: and real database servers.
        $schema = Manager::schema();
        $schema->disableForeignKeyConstraints();
        if ('pgsql' === Manager::connection()->getDriverName()) {
            // which refuses to drop a table that a foreign key refers to
            $schema->dropAllTables();
        }

        foreach ($schema->getTables() as $table) {
            $schema->dropIfExists(\is_array($table) ? ($table['name'] ?? '') : $table);
        }

        $schema->enableForeignKeyConstraints();

        // close the connection now: the provider, the subscriber and the dispatcher hold each other, so the connection
        // would only be freed by the garbage collector, and a database server limits its clients
        $this->provider->reset();
        Manager::connection()->disconnect();
    }

    /**
     * Concrete implementation of the abstract method declared in EloquentProviderTrait.
     */
    private function getDefaultConnection(): Connection
    {
        return Manager::connection();
    }

    /**
     * Builds an Eloquent connection config array from the DATABASE_URL environment variable.
     * Falls back to SQLite in-memory when DATABASE_URL is not set.
     *
     * Supported URL formats:
     *   sqlite:///:memory:
     *   mysql://user:password@host/database?serverVersion=8&charset=utf8mb4
     *   pgsql://user:password@host/database?serverVersion=15&charset=utf8
     *   mysql://user:password@host/database?serverVersion=11&charset=utf8mb4  (MariaDB)
     */
    private function buildConnectionConfig(): array
    {
        $url = $_ENV['DATABASE_URL'] ?? getenv('DATABASE_URL') ?: 'sqlite:///:memory:';
        $parsed = parse_url((string) $url);
        $driver = $parsed['scheme'] ?? 'sqlite';

        if ('sqlite' === $driver) {
            $database = isset($parsed['path']) && '/:memory:' !== $parsed['path']
                ? mb_ltrim($parsed['path'], '/')
                : ':memory:';

            return ['driver' => 'sqlite', 'database' => $database, 'prefix' => ''];
        }

        parse_str($parsed['query'] ?? '', $query);

        return [
            'driver' => $driver,
            'host' => $parsed['host'] ?? '127.0.0.1',
            'port' => $parsed['port'] ?? ('pgsql' === $driver ? 5_432 : 3_306),
            'database' => mb_ltrim($parsed['path'] ?? '/auditor', '/'),
            'username' => $parsed['user'] ?? 'auditor',
            'password' => $parsed['pass'] ?? '',
            'charset' => $query['charset'] ?? 'utf8mb4',
            'prefix' => '',
        ];
    }

    private function createAndInitEloquentProvider(): void
    {
        $this->provider = $this->createEloquentProvider();
    }

    private function setupAuditSchemas(): void
    {
        new SchemaManager($this->provider)->updateAuditSchema();
    }

    /**
     * Override this method (not setUp) to declare which entities are audited.
     */
    private function configureEntities(): void
    {
        // No audited entities configured
    }

    /**
     * Override this method to create entity tables.
     */
    private function setupEntitySchemas(): void
    {
        // No entity schemas
    }

    /**
     * Override this method to seed test data.
     */
    private function setupEntities(): void {}
}
