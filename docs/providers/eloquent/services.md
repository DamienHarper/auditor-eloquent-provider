# Services

> **AuditingService and StorageService — the building blocks of the EloquentProvider**

The EloquentProvider relies on two types of services: **AuditingService** (source of changes) and **StorageService** (destination of audit entries).

## 🔍 Overview

| Service           | Interface                | Responsibility                                         |
|-------------------|--------------------------|--------------------------------------------------------|
| `AuditingService` | `AuditingServiceInterface` | Subscribes to Eloquent events and captures changes   |
| `StorageService`  | `StorageServiceInterface`  | Provides the connection used to persist audit entries|

Both services extend `EloquentService` and wrap an Illuminate `Connection` object.

## 🔌 AuditingService

The `AuditingService` wraps the database connection from which Eloquent model events originate.

When `EloquentProvider::registerAuditingService()` is called, it automatically registers the `EloquentSubscriber` on the Eloquent model event dispatcher.

### Constructor

```php
use DH\Auditor\Provider\Eloquent\Service\AuditingService;
use Illuminate\Database\Capsule\Manager;

$auditingService = new AuditingService(
    'default',              // Service name
    Manager::connection()   // Illuminate\Database\Connection
);
```

### Registration

```php
$provider->registerAuditingService($auditingService);
// ↑ This also subscribes to Eloquent's 'created', 'updated', 'deleted',
//   'pivotAttached', 'pivotDetached' events automatically.
```

> [!IMPORTANT]
> The Eloquent event dispatcher must be set **before** registering the auditing service. Calling `Capsule::bootEloquent()` (or Laravel's boot) initialises the dispatcher. If you replace the dispatcher later, you need to re-register the service.

## 💾 StorageService

The `StorageService` wraps the connection used to write audit entries. This can be the same connection as the auditing service (single database) or a different one (multi-database).

### Constructor

```php
use DH\Auditor\Provider\Eloquent\Service\StorageService;
use Illuminate\Database\Capsule\Manager;

$storageService = new StorageService(
    'default',              // Service name
    Manager::connection()   // Illuminate\Database\Connection
);
```

### Registration

```php
$provider->registerStorageService($storageService);
```

## 🔗 Single Database Setup

The most common setup uses the same connection for both services:

```php
<?php

use DH\Auditor\Provider\Eloquent\Service\AuditingService;
use DH\Auditor\Provider\Eloquent\Service\StorageService;
use Illuminate\Database\Capsule\Manager;

$connection = Manager::connection();

$provider->registerAuditingService(new AuditingService('default', $connection));
$provider->registerStorageService(new StorageService('default', $connection));
```

## 🗄️ Multi-Database Setup

For multi-database setups, register multiple services with distinct names and configure a storage mapper:

```php
<?php

use Illuminate\Database\Capsule\Manager;

$capsule = new Manager();

// Application database
$capsule->addConnection([
    'driver'   => 'mysql',
    'host'     => 'db-app',
    'database' => 'my_app',
    'username' => 'app',
    'password' => 'secret',
], 'app');

// Dedicated audit database
$capsule->addConnection([
    'driver'   => 'mysql',
    'host'     => 'db-audit',
    'database' => 'my_audit',
    'username' => 'audit',
    'password' => 'secret',
], 'audit');

$capsule->setAsGlobal();
$capsule->bootEloquent();

// Auditing from the application connection
$provider->registerAuditingService(
    new AuditingService('app', Manager::connection('app'))
);

// Storage into the audit connection
$provider->registerStorageService(
    new StorageService('audit', Manager::connection('audit'))
);
```

> [!NOTE]
> See [Multi-Database](multi-database.md) for a complete guide including the `storage_mapper` callback.

## 🔎 Retrieving Services

```php
// Get all registered auditing services
$auditingServices = $provider->getAuditingServices();

// Get all registered storage services
$storageServices = $provider->getStorageServices();

// Get the storage service responsible for a specific model
$storageService = $provider->getStorageServiceForEntity(App\Model\Post::class);

// Get the underlying connection from a service
$connection = $storageService->getConnection();
```

---

## Next Steps

- 🗄️ [Multi-Database Setup](multi-database.md)
- 🛠️ [Schema Management](schema.md)
- ⚙️ [Configuration Reference](configuration.md)
