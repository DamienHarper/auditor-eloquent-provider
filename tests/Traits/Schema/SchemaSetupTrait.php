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

        // Fresh Capsule for each test (SQLite in-memory → guaranteed empty DB)
        $capsule = new Manager();
        $capsule->addConnection([
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
        ]);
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

        // SQLite :memory: drops automatically when the connection closes,
        // but explicitly drop tables to avoid cross-test pollution if the
        // same connection were reused.
        $schema = Manager::schema();
        foreach ($schema->getTables() as $table) {
            $schema->dropIfExists(\is_array($table) ? ($table['name'] ?? '') : $table);
        }
    }

    /**
     * Concrete implementation of the abstract method declared in EloquentProviderTrait.
     */
    private function getDefaultConnection(): Connection
    {
        return Manager::connection();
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
