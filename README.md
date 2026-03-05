# auditor-eloquent-provider

[![PHP](https://img.shields.io/badge/PHP-%3E%3D8.4-blue)](https://php.net)
[![License](https://img.shields.io/badge/license-MIT-green)](LICENSE)

Eloquent ORM provider for the [`damienharper/auditor`](https://github.com/DamienHarper/auditor) audit-log library.

Tracks **inserts**, **updates**, **deletes**, **soft deletes**, and **many-to-many pivot changes** for any Eloquent model — with the same Reader/Query/Filter API as the Doctrine provider.

---

## Requirements

| Component | Version |
|-----------|---------|
| PHP | ≥ 8.4 |
| illuminate/database | ≥ 11.0 |
| damienharper/auditor | ≥ 5.0 |

## Installation

```bash
composer require damienharper/auditor-eloquent-provider
```

---

## Basic configuration

### Standalone (no Laravel)

```php
use DH\Auditor\Auditor;
use DH\Auditor\Configuration as AuditorConfiguration;
use DH\Auditor\Provider\Eloquent\EloquentProvider;
use DH\Auditor\Provider\Eloquent\Configuration;
use Illuminate\Database\Capsule\Manager;
use Illuminate\Events\Dispatcher;

// 1. Bootstrap Illuminate/Capsule
$capsule = new Manager();
$capsule->addConnection([
    'driver'   => 'sqlite',
    'database' => ':memory:',
]);
$dispatcher = new Dispatcher();
$capsule->setEventDispatcher($dispatcher);
$capsule->setAsGlobal();
$capsule->bootEloquent();

// Share the same dispatcher with Eloquent model events
\Illuminate\Database\Eloquent\Model::setEventDispatcher($dispatcher);
Manager::connection()->setEventDispatcher($dispatcher);

// 2. Create the provider
$provider = new EloquentProvider(
    new Configuration(),
    new \Symfony\Component\EventDispatcher\EventDispatcher()
);

// 3. Register audited entities
$provider->getConfiguration()->setEntities([
    App\Models\User::class   => null,
    App\Models\Post::class   => null,
]);

// 4. Create the Auditor and register the provider
$auditor = new Auditor(new AuditorConfiguration());
$auditor->registerProvider($provider);

// 5. Load attributes and register subscriber
$provider->registerAuditingService();
```

---

## Entity configuration

### Programmatic

```php
$provider->getConfiguration()->setEntities([
    App\Models\User::class => [
        'enabled'  => true,
        'roles'    => ['ROLE_ADMIN'],
        'ignored'  => ['password'],
    ],
    App\Models\Post::class => null,  // defaults
]);
```

### PHP Attributes

```php
use DH\Auditor\Attribute\Auditable;
use DH\Auditor\Attribute\Ignore;
use DH\Auditor\Attribute\Security;

#[Auditable]
#[Security(view: ['ROLE_ADMIN'])]
class User extends \Illuminate\Database\Eloquent\Model
{
    #[Ignore]
    protected string $password;
}
```

---

## Soft delete tracking

If a model uses `Illuminate\Database\Eloquent\SoftDeletes`, the provider automatically:

- **Soft delete** → audit entry of type `remove` + `extra_data = {"soft_delete": true}`
- **Force delete** → audit entry of type `remove` with no `soft_delete` flag
- **Restore** → audit entry of type `update` with `deleted_at` field showing the previous timestamp

No extra configuration required.

---

## Many-to-many pivot auditing

Because `BelongsToMany::attach()`/`detach()` performs raw SQL without firing Eloquent model events, M2M auditing requires the relation to use a **custom `Pivot` model**:

```php
// app/Models/PostTagPivot.php
use Illuminate\Database\Eloquent\Relations\Pivot;

class PostTagPivot extends Pivot {}
```

```php
// In Post model
public function tags(): BelongsToMany
{
    return $this->belongsToMany(Tag::class, 'post_tag')
                ->using(PostTagPivot::class);
}
```

With this in place, `$post->tags()->attach(...)` fires Eloquent model events on `PostTagPivot` and the subscriber captures them as `associate`/`dissociate` audit entries.

---

## Reading audit logs

```php
use DH\Auditor\Provider\Eloquent\Persistence\Reader\Reader;
use DH\Auditor\Provider\Eloquent\Persistence\Reader\Filter\SimpleFilter;
use DH\Auditor\Provider\Eloquent\Persistence\Reader\Filter\RangeFilter;
use DH\Auditor\Provider\Eloquent\Persistence\Reader\Query;
use DH\Auditor\Model\TransactionType;

$reader = new Reader($provider);

// All audit entries for Post, paginated
$entries = $reader->createQuery(Post::class)->execute();

// Only inserts
$query = $reader->createQuery(Post::class, [
    'type'      => TransactionType::INSERT,
    'page_size' => 25,
    'page'      => 1,
]);
$entries = $query->execute();

// Filter by object id
$query = $reader->createQuery(Post::class, ['object_id' => '42', 'page_size' => null]);

// Add filters manually
$query = $reader->createQuery(Post::class, ['page_size' => null]);
$query->addFilter(new SimpleFilter(Query::USER_ID, '7'));
$query->addFilter(new RangeFilter(Query::ID, 100, 200));
$query->addOrderBy(Query::CREATED_AT, 'DESC');
$entries = $query->execute();

// Count
$total = $query->count();

// Group by transaction hash
$byHash = $reader->getAuditsByTransactionHash('abc123');
```

### Available filters

| Class | Description |
|-------|-------------|
| `SimpleFilter` | Exact match on a column |
| `RangeFilter` | `BETWEEN` on a column |
| `DateRangeFilter` | Date range with timezone conversion |
| `NullFilter` | `IS NULL` on a column |
| `JsonFilter` | Match a key inside a JSON column |

### Query constants (filterable fields)

| Constant | Column |
|----------|--------|
| `Query::TYPE` | `type` |
| `Query::OBJECT_ID` | `object_id` |
| `Query::TRANSACTION_HASH` | `transaction_hash` |
| `Query::USER_ID` | `blame_id` |
| `Query::CREATED_AT` | `created_at` |
| `Query::ID` | `id` |

---

## Blame / user info

Implement a user provider callable on the auditor configuration:

```php
use DH\Auditor\Configuration as AuditorConfiguration;

$auditorConfig = new AuditorConfiguration();
$auditorConfig->setUserProvider(static function (): array {
    // Return info about the current user
    $user = auth()->user();
    return [
        'id'       => $user?->id,
        'username' => $user?->email,
        'ip'       => request()->ip(),
        'firewall' => 'main',
        'fqdn'     => gethostname() ?: null,
    ];
});
```

---

## Extra data

Attach arbitrary metadata to every audit entry via a global provider:

```php
$auditorConfig->setExtraDataProvider(static function (): array {
    return ['request_id' => (string) Str::uuid()];
});
```

The data is stored in the `extra_data` JSON column and accessible as `$entry->extraData['request_id']`.

---

## Multi-connection setup

When audit rows should be written to a different DB connection than the audited models, provide a storage mapper callable:

```php
$provider->getConfiguration()->setStorageMapper(
    static fn (string $entity): string => 'audit_connection'
);
```

---

## Schema management

The `SchemaManager` creates and updates audit tables automatically:

```php
use DH\Auditor\Provider\Eloquent\Persistence\Schema\SchemaManager;

$schemaManager = new SchemaManager($provider);
$schemaManager->updateAuditSchema();  // idempotent — safe to call on every deploy
```

Each audited entity gets an `{entity_table}_audit` table (configurable via `table_prefix` / `table_suffix` in `Configuration`).

---

## Running tests

```bash
composer install
composer test            # all tests (SQLite in-memory)
composer test:coverage   # with Xdebug coverage
```

## Code quality

```bash
composer qa              # rector + cs-fix + phpstan
composer cs-fix          # style only
composer phpstan         # static analysis
```

---

## License

MIT — see [LICENSE](LICENSE).
