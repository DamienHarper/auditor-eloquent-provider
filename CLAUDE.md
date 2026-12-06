# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

## Commands

All commands run inside Docker — no local PHP required. The `php` and `db` variables default to `8.4` and `sqlite`.

```bash
make tests                        # run PHPUnit (SQLite, PHP 8.4)
make tests php=8.5 db=mysql       # run with MySQL on PHP 8.5
make tests args='--filter=SchemaManagerTest'  # run a single test class

make qa                           # rector + cs-fix + phpstan (full QA)
make rector                       # apply Rector transformations
make rector-check                 # dry-run Rector (preview only)
make cs-fix                       # fix code style
make phpstan                      # static analysis

make help                         # list all targets and options
```

Composer scripts run locally (require a local PHP/vendor):
```bash
composer test            # PHPUnit, SQLite in-memory
composer qa              # rector + cs-fix + phpstan
```

## Architecture

### Core concept
This library is an **Eloquent ORM provider** for [`damienharper/auditor`](https://github.com/DamienHarper/auditor). It implements the two-service pattern defined by the core: an `AuditingService` (detects changes) and a `StorageService` (persists audit entries).

### Entry points
- **`EloquentProvider`** (`src/EloquentProvider.php`) — the main class. Wired to the auditor core via `$auditor->registerProvider($provider)`. Calling `registerAuditingService()` automatically subscribes `EloquentSubscriber` to Eloquent model events.
- **`Configuration`** (`src/Configuration.php`) — holds table prefix/suffix, ignored columns, per-entity options, storage mapper, viewer settings. Lazily loads PHP attributes via `AttributeLoader` on first `getEntities()` call.

### Change detection flow
`EloquentSubscriber` listens to Eloquent's `created`, `updated`, `deleted`, `pivotAttached`, `pivotDetached` events → feeds `TransactionManager` → `TransactionProcessor` builds diffs using `AuditTrait` → dispatches a `LifecycleEvent` → `EloquentProvider::persist()` writes via raw PDO (prepared statement cache keyed by `spl_object_id(pdo).table`).

### Attributes
`#[Auditable]`, `#[Ignore]`, `#[Security]`, `#[Mask]` and `#[AuditRoot]` come from `damienharper/auditor` core (`DH\Auditor\Attribute\*`). `AttributeLoader` reads them via reflection with a static cache (`#[Ignore]` and `#[Mask]` also on the class, with `field:`); programmatic config in `Configuration::$entities` wins option by option, `ignored_columns` and `roots` are merged, `masks` merged field by field. `#[Mask]` values are replaced through the core `Masker` (keyed with the `mask_secret` option).

### Audit format (schema v2)
Audit tables: `schema_version`, `transaction_id` (ULID), `blame` (JSON: `username`, `user_fqdn`, `user_firewall`, `ip`, plus `impersonator` and `via`), `diffs` as `source` + `changes` (both `old` and `new` always present). `SchemaManager::updateAuditTable()` upgrades a legacy table in place (adds the v2 columns, marks old rows `schema_version` 1, keeps the legacy columns that `Entry::fromArray()` still reads). The blame context in force at the first change of a DB transaction applies to the whole transaction.

### Audit roots
`RootResolver` follows the root paths (single-valued relations) when the change is recorded (`deleting` for removals), old and new values when an update changes the foreign key; relations not loaded are queried without `getRelationValue()` so lazy-loading prevention does not apply. `EloquentProvider::persist()` writes `{table_prefix}audit_root` rows (once per root, entity and transaction); `Reader::getAuditsByRoot()` and `RootFilter` read them.

### Reader / Query
`Reader` (`src/Persistence/Reader/Reader.php`) creates `Query` objects backed by Illuminate's Query Builder. Filters (`SimpleFilter`, `DateRangeFilter`, `RangeFilter`, `JsonFilter`, `NullFilter`) are applied via `whereRaw` with named→positional placeholder conversion.

### Schema
`SchemaManager` (`src/Persistence/Schema/SchemaManager.php`) creates/updates audit tables using the Illuminate Schema Builder. It is idempotent — safe to run on every deploy.

### Services
`AuditingService` and `StorageService` both extend `EloquentService` which wraps an Illuminate `Connection`. They can point to the same connection (default) or different ones (multi-database via `storage_mapper`).

### Important wiring constraint
The Eloquent `Model` event dispatcher and the database `Connection` event dispatcher **must be the same instance** for pivot (M2M) events to be captured:
```php
$dispatcher = new Dispatcher();
Model::setEventDispatcher($dispatcher);
Manager::connection()->setEventDispatcher($dispatcher);
```

### Tests
`SchemaSetupTrait` (`tests/Traits/Schema/SchemaSetupTrait.php`) bootstraps a fresh Capsule per test and reads the `DATABASE_URL` env var to build the connection config (falls back to SQLite `:memory:`). All tests inherit this trait; `tearDown` drops all tables with FK constraints disabled.
