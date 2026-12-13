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
composer docs:reference  # rewrite the generated options table of docs/
```

## Architecture

### Core concept
This library is an **Eloquent ORM provider** for [`damienharper/auditor`](https://github.com/DamienHarper/auditor). It implements the two-service pattern defined by the core: an `AuditingService` (detects changes) and a `StorageService` (persists audit entries).

### Entry points
- **`EloquentProvider`** (`src/EloquentProvider.php`) — the main class. Wired to the auditor core via `$auditor->registerProvider($provider)`. Calling `registerAuditingService()` automatically subscribes `EloquentSubscriber` to Eloquent model events.
- **`Configuration`** (`src/Configuration.php`) — holds table prefix/suffix, ignored columns, per-entity options, storage mapper, viewer settings. Lazily loads PHP attributes via `AttributeLoader` on first `getEntities()` call.

### Change detection flow
`EloquentSubscriber` listens to Eloquent's `created`, `updated`, `deleted`, `pivotAttached`, `pivotDetached` events → feeds `TransactionManager` → `TransactionProcessor` builds diffs using `AuditTrait` → dispatches a `LifecycleEvent` → `EloquentProvider::persist()` writes via raw PDO (prepared statement cache keyed by `spl_object_id(pdo).table`). Changes are buffered per connection and processed on `TransactionCommitting` (just before the COMMIT of the outermost transaction, so the audits are in the same transaction; on failure the subscriber rolls back itself, `Connection::transaction()` does not, and rethrows) or right away in auto-commit mode; `TransactionBeginning` keeps a savepoint of the buffer per level (`Transaction::savepoint()`), so that rolling back a nested transaction forgets only its changes (`rollbackTo()`). Inside a test transaction (Laravel's `RefreshDatabase`/`DatabaseTransactions`: level 1, begun without events, never committed), detected by `EloquentSubscriber::isInTestTransaction()` from the connection's transaction manager (a level-1 pending transaction that `callbackApplicableTransactions()` leaves out, as for after-commit callbacks; no dependency on laravel/framework): changes at level 1 are flushed right away, and each transaction that begins registers first an `afterCommit()` callback that writes the changes once the level is back to 1 (before the callbacks of the application; `TransactionCommitted` as a fallback), rolling back to the `trans2` savepoint (never released by Laravel) on failure (`TestTransactionsManager` fixture).

### Attributes
`#[Auditable]`, `#[Ignore]`, `#[Security]`, `#[Mask]` and `#[AuditRoot]` come from `damienharper/auditor` core (`DH\Auditor\Attribute\*`). `AttributeLoader` reads them via reflection with a static cache (`#[Ignore]` and `#[Mask]` also on the class, with `field:`); programmatic config in `Configuration::$entities` wins option by option, `ignored_columns` and `roots` are merged, `masks` merged field by field. `#[Mask]` values are replaced through the core `Masker` (keyed with the `mask_secret` option); `Configuration::getEntities()` validates the masks (strategy, secret) so that a bad mask throws at the first model event, before the write. The attributes of a class listed in `entities` are read even without `#[Auditable]`, which only adds unlisted classes.

### Columns and removals
`AuditTrait::columnFilter()` gives the ignored columns (global, per entity, `#[Ignore]`, plus `Configuration::resolveIgnoredColumns()` of the `ignored_columns_resolver`) and the `audited_columns` allowlist (configuration only); ignoring always wins. They filter the insert/update diffs and the remove snapshot; a pivot entry is skipped when its relation is ignored (as in Doctrine; `audited_columns` does not apply). With `full_snapshot_on_remove`, `EloquentSubscriber::onDeleting` keeps `getRawOriginal()` (stored values, before a soft delete sets `deleted_at`) in `Transaction::setRemovalSnapshot()` (first removal kept, like its remove entry and extra data; part of the savepoints), and `removalSnapshot()` writes them as `old`. With `skip_disabled_entities`, `Configuration::isAuditTableSkipped()` (snapshot of the entities `enabled === false`, taken with the attributes at the first call, through `AttributeLoader` when no provider is set yet, kept across the attribute loading of `getEntities()`) makes `hasAuditTable()` false: `SchemaManager` (audit tables and the root index) and the `Reader` skip them, `enableAuditFor()` throws. `isAudited()` honours `Auditor::disableAuditing()`.

### Diff format
`AuditTrait::diff()`: masked fields first (no label, no deep diff), then the fields with a JSON cast (`isJsonCast()`: array, json, object, collection, `AsArrayObject`, `AsCollection`; not the encrypted casts) whose raw old/new values decode to arrays or null become deep diffs listed in `deep_diffs` (algorithm of Doctrine, empty deep diff included, except that a value set to null records its keys as `old` and that keys only reordered are no change), then `labelled()` wraps the values of a `diff_label_resolvers` field (`#[DiffLabel]`, a property declared by a class wins over the class attribute, a class over its parents; merged field by field with the option) as `{value, label}` when the PSR-11 locator (`EloquentProvider::setDiffLabelResolverLocator()`) has the resolver. `summarize()` takes the `entity_label_resolver` label first. A generated (incrementing) key is left out of the insert changes and the remove snapshot unless `audited_columns` lists it (`isGeneratedKey()`), as in Doctrine (the `source` holds it).

### Pivot entries
A Pivot does not know its relation: `EloquentSubscriber::pivotRelation()` reads it from the call stack (`debug_backtrace()`, objects, no args), as the innermost `BelongsToMany` with the pivot's parent and table (`attach()`, `detach()`, `sync()`, `toggle()`…); its name is written as `source.field` (null for a pivot saved by the application itself; `target.field` always null), its related key kept in the mapping (`related_key`). `TransactionProcessor::auditedPivots()` drops the entries of ignored relations, then `pivotTargets()` reads the related models for `target.label` by that related key (primary key without relation), once per class and transaction (models of the transaction first, then `whereIn()` without global scopes, by 500), only when a label needs them (`entity_label_resolver`, or a `__toString()` of the class); otherwise or when gone, `Class#key`, the key under the related key name. Best effort: a read that fails (`readTargets()`, in a savepoint on PostgreSQL inside a transaction, where a failed statement aborts it) or a throwing `entity_label_resolver` gives `Class#key`, never a rollback (unlike the label of the source).

### Audit format (schema v2)
Audit tables: `schema_version`, `transaction_id` (ULID), `blame` (JSON: `username`, `user_fqdn`, `user_firewall`, `ip`, plus `impersonator` and `via`), `diffs` as `source` + `changes` (both `old` and `new` always present). `SchemaManager::updateAuditTable()` upgrades a legacy table in place (adds the v2 columns, `schema_version` with a default of 1 then 2 so old rows are marked by the same statement, widens `type` and `created_at`, keeps the legacy columns that `Entry::fromArray()` still reads). The blame context in force at the first change of a DB transaction applies to the whole transaction.

### Audit roots
`RootResolver` follows the root paths (single-valued relations) when the change is recorded (`deleting` for removals), old and new values when an update changes the foreign key; relations not loaded are queried without `getRelationValue()` so lazy-loading prevention does not apply, and without the global scopes of the related model. The `root_resolver` option (`callable(Model): array<string, ?Model>`, `Configuration::resolveRoots()`) adds roots, keyed by path or role, and makes `hasRoots()` true for every model; the key of a root not saved yet is read when the entries are written (`RootReference::$root`). `EloquentProvider::persist()` writes `{table_prefix}audit_root` rows (once per root, entity and transaction); `Reader::createRootQuery()` (`RootQuery`: one `Query` per audit table, merged by keyset cursors, `CursorFilter`; the root's own query and its indexed query on one table do not overlap, `ExcludedObjectFilter`) and `RootFilter` read them; `Reader` implements the core `AuditReaderInterface` (`getReadableEntities()`, `find()` on `RootQuery` sources, `TransactionIdFilter`, `CreatedAtFilter`, `FieldValueFilter` for `fieldValues`) and `AuditStatisticsInterface` (`count()`, `countActionsByDay()`, through `RootQuery::countByEntity()` / `countTransactionsByDay()`). `RootIndexRebuilder` (public service, for the Artisan command of auditor-laravel) rebuilds missing rows by replaying the diffs (belongsTo/morphTo foreign keys only, kept per class and object; the next relations from the history of the intermediate models; entity read from `source.class`, or `@source.class` of the legacy entries, whose foreign keys are read but which are not indexed), written by chunks of 500 checked against the index per chunk.

### Batch INSERT and compression
With `batch_size` > 0 (`'auto'`, the default, is 500 unless `EloquentProvider::batchSize()` sees that something can read the id: a `LifecycleEvent` listener after the `AuditEventSubscriber`, the subscriber not listed, or another storage provider), `EloquentSubscriber::process()` gives the provider an `AuditInsertBuffer` (`useInsertBuffer()`, previous one restored) while a transaction is processed, then flushes it (before the COMMIT, or right after the change in auto-commit mode); `persist()` buffers the entry and its root rows (no `id` in the payload) and `fail()`s the buffer on an exception, which `flush()` rethrows. Rows per statement: 99 on SQLite, 500 on MySQL/PostgreSQL, statements closed before 1 MiB of strings (`mb_strlen(…, '8bit')`); PostgreSQL needs no cast. A statement of one row (auto-commit mode, mostly) runs the provider's cached single-row statement (`prepareRowInsert()`, passed to the buffer as a closure): pdo_pgsql prepares on the server, a statement prepared per change cost a prepare and a `DEALLOCATE` round trip each (1.2.0). A cached statement keeps its PDO open: on a cache miss, the statements of a PDO that no storage connection holds any more (`getRawPdo()`, replaced by a reconnection) are dropped. `compression` (MariaDB only, `MySqlConnection::isMaria()`): `SchemaManager::syncCompression()` reads `information_schema` and `MODIFY`s `diffs`/`extra_data` to `JSON [COMPRESSED] NULL DEFAULT NULL`, at creation and on every update (both ways).

### Reader / Query
`Reader` (`src/Persistence/Reader/Reader.php`) creates `Query` objects backed by Illuminate's Query Builder, with the `read_scope` callable applied through `Query::constrain()` (its filters ANDed apart from the others, never merged, kept by `resetQueryPart('filters')`); `changed_field` and `blame_origin` options, `getLastChanges()` (core `ChangeExtractor`, on `Query::iterate()` raw rows) and `getFieldHistory()`. Filters (`SimpleFilter`, `DateRangeFilter`, `RangeFilter`, `NullFilter`, and the `QueryAwareFilterInterface` ones: `RootFilter`, `ChangedFieldFilter`, `FieldValueFilter`, `BlameOriginFilter`, `ImpersonatorFilter`, `JsonFilter`, platform SQL through `JsonPlatformHelper`) are applied via `whereRaw` with named→positional placeholder conversion: no `::` cast in their SQL (use `CAST(… AS jsonb)`), bare column names (no alias). `Query::iterate()` pages by keyset (batches of 1,000, after the last row read) when the order ends with the id and only sorts on `id`, `created_at` and the `COALESCE`d transaction id of a v2 table, on SQLite/MySQL/MariaDB/PostgreSQL; otherwise `cursor()`. `RootFilter` is a `(object_id, transaction_id) IN (SELECT …)` where row values compare (SQLite ≥ 3.15), a correlated `EXISTS` elsewhere. `Query::transactions()`/`transactionsAfter()` (cursor page)/`transactionsOf()`/`countTransactions*()`/`transactionEntries()` are ported from Doctrine (walk of the `created_at` index for the first 10,000 transactions of one table; an upgraded legacy table, which keeps `transaction_hash`, is grouped with `COALESCE(transaction_id, transaction_hash)`). Pivot entries carry their relation in `source.field`: `ChangedFieldFilter` finds them by relation name. `JsonFilter` compares the value at the path read as text (a JSON null as SQL NULL, booleans as `true`/`false`, numbers as their JSON text; path bound as a parameter) with the value written the same way (on MariaDB, whose text columns keep the escapes of `json_encode()`, the keys of the path are written escaped too), and falls back to `LIKE` patterns without JSON support (no PHP warning, which Laravel turns into an exception; exception in strict mode); its fallback is tested on SQLite and MariaDB only, whose JSON columns keep the text written.

### Retention, snapshots and export
Services for the Artisan commands of auditor-laravel, ported from Doctrine. `RetentionPruner` (`src/Persistence/Retention/`): `max_age` / `max_entries` model options (from `#[Auditable(maxAge:, maxEntries:)]` through `AttributeLoader`, an explicit option wins key by key, `null` disables), `getPolicies()` reports every invalid policy at once, `pruneEntity()` deletes through the query builder and returns the statements (`Grammar::compileDelete()` + `substituteBindingsIntoRawSql()`), then the orphan `audit_root` rows; no discriminator, so models sharing a table share the policy. `Snapshotter` (`src/Auditing/Snapshot/`): rows by key without global scopes, `TransactionProcessor::snapshot()` (insert entries with `"snapshot": true`, skipped when the object already has an entry unless `force`), one storage transaction, one ULID and one `AuditInsertBuffer` per batch. `AuditExporter` (`src/Persistence/Export/`): NDJSON / JSON / CSV of `Entry::toArray()` through `Reader` queries (roles and `read_scope` apply; without models named, the models denied are left out), every query built before the first write, `from`/`to` converted to the auditor timezone, CSV per RFC 4180 (`escape: ''`).

### Generated documentation
The options table of `docs/providers/eloquent/configuration.md` (between `<!-- reference:options -->` and `<!-- /reference -->`) is generated by `tests/Docs/` from `Configuration::configureOptions()` (descriptions in `setInfo()`, Markdown with links to the sections of the page; a lazy or nested default is refused): run `composer docs:reference` after changing an option, `DocsReferenceTest` fails otherwise.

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

### Performance guards
`tests/Persistence/StatementCountTest.php` asserts the exact number of statements prepared and executed on the audit tables (and every read) per scenario and `batch_size`, through `tests/Fixtures/StatementLog` (`PDO::ATTR_STATEMENT_CLASS` on the connection's PDO: attach it before the provider prepares anything, a statement keeps its class; `exec()` and `unprepared()` are not seen). A change that adds a statement fails it: update the expected values only for a change that saves one, or that is meant. `benchmarks/AuditBench.php` (`composer bench`, `BENCH_N`, `BENCH_BATCH_SIZE`, `BENCH_DATABASE_URL`) runs on each pull request through `.github/workflows/bench.yml`, against the base branch (`benchmarks/report.php`, not blocking); dispatched by hand against the previous tag before a release.

### Tests
`SchemaSetupTrait` (`tests/Traits/Schema/SchemaSetupTrait.php`) bootstraps a fresh Capsule per test and reads the `DATABASE_URL` env var to build the connection config (falls back to SQLite `:memory:`). All tests inherit this trait; `tearDown` drops all tables with FK constraints disabled, then resets the provider and disconnects (otherwise the connections, held in reference cycles, pile up until the GC runs and PostgreSQL refuses new clients under coverage). A test class that declares its own `setUp()`/`tearDown()` replaces the trait's: alias it (`use BlogSchemaSetupTrait { tearDown as private dropTables; }`) and call it, `parent::tearDown()` would skip it. With MySQL/MariaDB, JSON columns do not keep the order of the keys: compare decoded arrays after `ksort()`.
