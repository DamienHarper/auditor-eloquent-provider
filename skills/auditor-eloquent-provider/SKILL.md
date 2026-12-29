---
name: auditor-eloquent-provider
description: "Use when auditing Eloquent models with damienharper/auditor-eloquent-provider 1.x (the Eloquent provider of the auditor audit-log library) outside auditor-laravel or below it: standalone setup with Illuminate Database, configuration, #[Auditable]/#[Ignore]/#[Mask]/#[Security]/#[DiffLabel]/#[AuditRoot] attributes, audit tables, transactions, reading audits with the Reader, Query, filters and root histories, retention, snapshots, export and integrity (hash chain, signed checkpoints). Targets the 1.x line (auditor 5.x)."
---

# auditor-eloquent-provider (1.x)

Eloquent ORM provider of [`damienharper/auditor`](https://github.com/DamienHarper/auditor). It listens to Eloquent model
events, turns the changes of audited models into audit entries (insert, update, remove, associate, dissociate) and writes
them to one audit table per model table (`posts` → `posts_audit`). Inside a database transaction, the entries are
written **in that transaction, just before its `COMMIT`**. It also reads them back (`Reader`, `Query`, filters, root
histories).

Namespace: `DH\Auditor\Provider\Eloquent`; core classes (`Auditor`, `Configuration`, attributes, `Entry`): `DH\Auditor`.
The audit format (schema v2) is the one of `auditor-doctrine-provider` 2.x.

## Laravel application? Use auditor-laravel

In a Laravel application, install `damienharper/auditor-laravel` instead of wiring the provider by hand: it creates the
`Auditor`, the provider and its services from `config/auditor.php`, wires the user, IP and role checks to `Auth` and
`Gate`, and adds the Artisan commands and a viewer. Read its docs; this skill then still applies to attributes, audit
tables and the `Reader`.

## Versions

| Provider | auditor (core) | PHP | Illuminate (database, events, container) | Symfony components |
|---|---|---|---|---|
| 1.x (current) | ^5.2 | >= 8.4 | 11, 12 or 13 | ^8.1 (`event-dispatcher`, `options-resolver`, `uid`) |

A **Laravel** application needs **Laravel 13**: Laravel 11 and 12 pin Symfony 7, and this package needs Symfony 8.1.
Illuminate Database 11 and 12 remain usable standalone. Supported databases: MySQL, MariaDB, PostgreSQL, SQLite.

## Standalone setup

```php
use DH\Auditor\Auditor;
use DH\Auditor\Configuration as AuditorConfiguration;
use DH\Auditor\User\User;
use DH\Auditor\Provider\Eloquent\Configuration;
use DH\Auditor\Provider\Eloquent\EloquentProvider;
use DH\Auditor\Provider\Eloquent\Persistence\Schema\SchemaManager;
use DH\Auditor\Provider\Eloquent\Service\AuditingService;
use DH\Auditor\Provider\Eloquent\Service\StorageService;
use Illuminate\Database\Capsule\Manager;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Events\Dispatcher;
use Symfony\Component\EventDispatcher\EventDispatcher;

// 1. Eloquent (skip under Laravel). The Model dispatcher and the Connection dispatcher MUST be the same
//    instance: the transaction events and the pivot events go through it.
$capsule = new Manager();
$capsule->addConnection([...]);
$capsule->setAsGlobal();
$capsule->bootEloquent();
$dispatcher = new Dispatcher();
Model::setEventDispatcher($dispatcher);
Manager::connection()->setEventDispatcher($dispatcher);

// 2. Core auditor: a Symfony dispatcher (NOT the Illuminate one) carries the LifecycleEvents to the providers
$auditorConfiguration = new AuditorConfiguration(['timezone' => 'UTC']);
$auditorConfiguration->setUserProvider(fn (): ?User => new User('42', 'alice', App\Models\User::class)); // id, username, class
$auditorConfiguration->setSecurityProvider(fn (): array => [$clientIp, $guardName]);  // [ip, firewall]
$auditor = new Auditor($auditorConfiguration, new EventDispatcher());

// 3. Provider
$provider = new EloquentProvider(new Configuration([
    'table_suffix' => '_audit',
    'entities' => [App\Models\Post::class => ['enabled' => true]], // merged with the #[Auditable] models
]));
$connection = Manager::connection();
$provider->registerAuditingService(new AuditingService('default', $connection)); // subscribes to the model events
$provider->registerStorageService(new StorageService('default', $connection));   // where audit rows are written
$auditor->registerProvider($provider);

// 4. Create / upgrade the audit tables (idempotent: safe on every deploy)
(new SchemaManager($provider))->updateAuditSchema();
```

### Provider options (`DH\Auditor\Provider\Eloquent\Configuration`)

| Option | Default | Purpose |
|---|---|---|
| `table_prefix` / `table_suffix` | `''` / `'_audit'` | Audit table name: `{prefix}{table}{suffix}` |
| `ignored_columns` | `[]` | Attributes never audited, for every model |
| `entities` | `[]` | Per model: `enabled`, `ignored_columns`, `audited_columns` (allowlist), `roles` (`['view' => [...]]`), `masks`, `roots`, `diff_label_resolvers`, `max_age`, `max_entries`, `direct_queries`, `integrity` (`?bool`, wins over `#[Auditable(integrity:)]` and the provider option; models sharing an audit table must agree) |
| `storage_mapper` | `null` | `fn (string $model, array $storageServices): StorageService`; **required** with several storage services |
| `mask_secret` | `null` | Key of the `MaskStrategy::KeyedHash` hashes |
| `full_snapshot_on_remove` | `false` | A `remove` entry records every audited attribute as `old` |
| `skip_disabled_entities` | `false` | No audit table for models configured `enabled: false` |
| `ignored_columns_resolver` | `null` | `fn (Model $model): list<string>`, attributes to ignore per model instance |
| `entity_label_resolver` | `null` | `fn (Model $model): ?string`, label of a model in the diffs |
| `root_resolver` | `null` | `fn (Model $model): array<string, ?Model>`, extra audit roots |
| `read_scope` | `null` | `fn (Query $query, string $model): void`, restricts every query of the reader |
| `batch_size` | `'auto'` | Multi-row `INSERT`s of a transaction's entries: `'auto'` = by 500 unless a listener after the auditor's subscriber can read the `id` or another storage provider stores the entries; `0` = one `INSERT` each, `id` in the payload |
| `direct_queries` | `'ignore'` | `'warn'` logs (`$provider->setLogger()`) each `INSERT` / `UPDATE` / `DELETE` run without model event (query builder, relations, raw SQL, `saveQuietly()`) that changed rows of an audited model; `'audit'` writes an entry per row changed (`"direct": true`, `Entry::isDirect()`); also a model option and `#[Auditable(directQueries:)]`, which win |
| `direct_queries_max_rows` | `1000` | With `'audit'`: rows a statement may change |
| `direct_queries_unsupported` | `'throw'` | With `'audit'`: a statement that cannot be audited (joins, CTE, `TRUNCATE`, `upsert()`, `REPLACE`, `INSERT … SELECT` on MySQL 8, `unprepared()`, change of the key, too many rows) throws an `UnauditableQueryException` (maybe as the previous of a `QueryException`); `'log'` runs it without audit and logs a warning |
| `compression` | `false` | MariaDB only: `diffs` / `extra_data` as `JSON COMPRESSED` |
| `integrity` | `false` | Chain the entries of every audited model (hash chain, see Integrity) |
| `integrity_signing_key` | `null` | Base64 Ed25519 secret key signing the checkpoints (`KeyPair::generate()`, ext-sodium) |
| `integrity_verify_keys` | `[]` | Base64 Ed25519 public keys of former signing keys, still accepted |
| `viewer` | `true` | Viewer settings read by the integrations |

Column options take **attribute names** (the keys of `$model->getAttributes()`). Ignoring always wins over
`audited_columns`. At runtime: `$configuration->enableAuditFor(Post::class)` / `disableAuditFor()`,
`$provider->isAudited(Post::class)`, `isAuditedField(Post::class, 'title')`, and `$auditor->disableAuditing()`.

## Model attributes (from the core, `DH\Auditor\Attribute`)

```php
use DH\Auditor\Attribute\{Auditable, AuditRoot, DiffLabel, Ignore, Mask, Security};
use DH\Auditor\Masking\MaskStrategy;

#[Auditable]                                    // enabled: true, maxAge: 'P7Y', maxEntries: 10_000, integrity: true optional
#[Security(view: ['ROLE_ADMIN'])]               // only declares roles: the core role_checker enforces them
#[Ignore(field: 'remember_token')]              // class form with field: (model attributes are not PHP properties)
#[Mask(field: 'password')]                      // stored as "***"
#[Mask(field: 'email', strategy: MaskStrategy::KeyedHash)] // HMAC-SHA256 keyed with mask_secret
#[DiffLabel(resolver: CategoryResolver::class, field: 'category_id')] // {value, label} in the diffs
#[AuditRoot('post')]                            // index the entries under the post of the comment
#[AuditRoot('post.author')]                     // and under its author
class Comment extends Model
{
    public function post(): BelongsTo { return $this->belongsTo(Post::class); }
}
```

- `#[Auditable]` adds a model; a model listed in `entities` is audited without it. Programmatic options win option by
  option; `ignored_columns` and `roots` are merged, `masks` and `diff_label_resolvers` merged field by field.
- `#[DiffLabel]` resolvers (`DH\Auditor\Contract\DiffLabelResolverInterface`) are looked up through a PSR-11 container:
  `$provider->setDiffLabelResolverLocator($container)`; without it, values are stored without label.
- `#[AuditRoot]` paths are chains of single-valued relations (`belongsTo`, `hasOne`, `morphOne`, `morphTo`,
  `hasOneThrough`); a collection relation throws.
- A `keyed_hash` mask without `mask_secret` throws at the first event of the model, before anything is written.

## What is recorded

- `insert`, `update`, `remove`: field diffs of the audited attributes, as `{"source": {...}, "changes": {"title":
  {"old": ..., "new": ...}}}`. A generated (incrementing) key is left out of the insert changes (the `source` holds it).
- Attributes with a JSON cast (`array`, `json`, `object`, `collection`, `AsArrayObject`, `AsCollection`; not the
  encrypted casts) are recorded as JSON deep diffs, listed in `deep_diffs`.
- `associate`, `dissociate`: many-to-many changes, **only through a custom pivot model**
  (`->belongsToMany(Tag::class)->using(PostTag::class)`); a plain `attach()` / `detach()` writes raw SQL and fires no
  model event. The entry is recorded on the parent under the relation name (`source.field`: `tags`), with the label
  of the related model (`target.label`); `ignored_columns` / `#[Ignore(field: 'tags')]` skip a relation.
- `forceDelete()` of a soft-deleted model is a `remove`.

## Transactions

- Inside `DB::transaction()` / `beginTransaction()`, the changes are buffered and written in that transaction, just
  before its `COMMIT`; a failure rolls the transaction back and the exception is thrown.
- Nested transactions belong to the outermost one; a rolled-back nested transaction leaves no entries.
- Outside a transaction (auto-commit), each entry is written right after the save, in its own statement.
- Laravel test transactions (`RefreshDatabase`, `DatabaseTransactions`) are handled: changes outside an application
  transaction are written right away, those of an application transaction when it commits.
- Audit entries stored on another connection are written before the `COMMIT`, but outside its transaction.
- Long-running workers (queue, Octane): call `$provider->reset()` between jobs (`ResetInterface`) to clear the cached
  statements and the transaction state.

## Audit tables (schema v2)

Columns: `id`, `schema_version` (2), `type`, `object_id`, `discriminator`, `transaction_id` (ULID), `diffs` (JSON),
`extra_data` (JSON), `blame_id`, `blame` (JSON: `username`, `user_fqdn`, `user_firewall`, `ip`, plus `impersonator`
and `via`), `created_at` (microseconds), plus `hash` / `previous_hash` (CHAR(64)) in a chained table.
`{table_prefix}audit_root` indexes entries under their audit roots; with integrity, `{table_prefix}audit_chain` (head of
each chained table), `{table_prefix}audit_checkpoint` (seals, prunes, redactions) and `{table_prefix}audit_verification`
(verification records) are created too.
`SchemaManager::updateAuditSchema()` creates missing tables and **upgrades legacy tables in place** (no migrate
command): old rows keep `schema_version` 1 and stay readable.

## Reading audits

```php
use DH\Auditor\Provider\Eloquent\Persistence\Reader\Reader;
use DH\Auditor\Provider\Eloquent\Persistence\Reader\Query;
use DH\Auditor\Provider\Eloquent\Persistence\Reader\Filter\{DateRangeFilter, JsonFilter};

$reader = new Reader($provider);
$query = $reader->createQuery(Post::class, ['object_id' => 42, 'type' => 'update', 'page_size' => 20]);
$entries = $query->execute();         // list<Entry>, most recent first
$total = $query->count();
$result = $reader->paginate($query, page: 2, pageSize: 25);

$query->addFilter(new DateRangeFilter(Query::CREATED_AT, new \DateTimeImmutable('-7 days')));
$query->addFilter(new JsonFilter('extra_data', 'tenant', $tenantId));   // value at a JSON path, compared as text
$reader->getAuditsByTransactionId($ulid);                               // every entry of one transaction
```

- `createQuery()` options: `object_id`, `type`, `blame_id` (`user_id`), `transaction_id`, `changed_field`,
  `blame_origin` (`http`, `console`, `messenger`, `agent`, `system`), `root` (`[RootClass, id, paths?]`), `page`, `page_size`.
- Filters (`...\Reader\Filter\`): `SimpleFilter`, `DateRangeFilter` (inclusive bounds, compared to the microsecond
  and without conversion: give them in the auditor timezone), `RangeFilter`, `NullFilter`, `JsonFilter`, `ChangedFieldFilter`, `BlameOriginFilter`,
  `ImpersonatorFilter`, `RootFilter`. `ChangedFieldFilter`, `BlameOriginFilter` and `ImpersonatorFilter` need native
  JSON (MySQL 5.7, MariaDB 10.2.3, PostgreSQL 9.4, SQLite 3.38); `JsonFilter` falls back to `LIKE` patterns without it
  (`strict: true` throws instead).
- A model whose `view` roles the user lacks throws `AccessDeniedException` (through the core `role_checker`).
- Pages of actions: `$query->transactions(limit: 25, offset: 0)` (`TransactionSummary` list) and
  `countTransactions()`, rather than paginating entries; deep pages by cursor: `transactionsAfter(end($page), 25)`.
- Large reads (exports): `$query->iterate()` yields raw rows by batches of 1,000 (keyset on the id), memory flat.
- History of a root across audit tables: `$reader->createRootQuery(Post::class, 42)` → `RootQuery`;
  `fetch(20, after: $cursor)` or `fetchTransactions(20)` return a `RootPage` (`entries`, `group()`, `lastCursor`).
  Only the role of the root is checked.
- Provider-agnostic: `$reader->find(new EntryCriteria(...), 20, $after)` returns an `EntryPage` (core
  `AuditReaderInterface`); `getReadableEntities()` lists the models the user can read. With auditor 5.2, the
  `origins`, `anonymous`, `impersonated`/`impersonatorId`, `fieldValues` (`new FieldValue('status', 'cancelled')`,
  `FieldValueFilter`) and `extraData` criteria; `count($criteria)` (an `EntryCount`: entries, actions, per model) and
  `countActionsByDay($criteria)` count with the same criteria (`AuditStatisticsInterface`).
- `$reader->getLastChanges(Post::class, 42, ['title'])` gives the last `Change` per field;
  `getFieldHistory(Post::class, 42, 'title')` returns a `Query`.

### `Entry` (`DH\Auditor\Model\Entry`)

`$entry->type` is a plain string, `$entry->extraData` is already decoded (no `json_decode()`), `$entry->blame` is the
decoded blame with the `username`, `userFqdn`, `userFirewall`, `ip`, `impersonator` and `via` shortcuts;
`getDiffs()` returns the `changes`, `getDiffSource()` / `getDiffTarget()` the summaries, `isDeepDiff($field)` tells a
JSON deep diff. There is no `transactionHash`: `transactionId` is a ULID.

## Retention, snapshots, export

Services for commands or scheduled jobs (auditor-laravel wraps them in `audit:clean`, `audit:snapshot`,
`audit:export`, `audit:roots:rebuild`):

- `Persistence\Retention\RetentionPruner`: `pruneEntity($model, $policy, $defaultCutoff, dryRun:)` deletes by
  `max_age` / `max_entries` (from the options or `#[Auditable(maxAge:, maxEntries:)]`) and the orphan root rows.
- `Auditing\Snapshot\Snapshotter`: `snapshot(Post::class, batchSize: 500)` records the current rows as `insert`
  entries flagged `"snapshot": true`, skipping models that already have a history unless `force: true`.
- `Persistence\Export\AuditExporter`: `export($write, format: 'ndjson'|'json'|'csv', entities: [...], from:, to:,
  anonymize:)` through the `Reader` (roles and `read_scope` apply).
- `Auditing\Root\RootIndexRebuilder`: `rebuild(?array $models, bool $dryRun)` indexes existing entries under their
  roots by replaying the diffs.

## Reverting an action

`(new Reverter($provider))->plan($transactionId)` / `->revert($transactionId, ConflictStrategy::Refuse)`
(`Persistence\Revert`) puts back everything a transaction wrote, through Eloquent (observers run) on models of its own:
refresh the ones already loaded. The unit is the database transaction: outside of `DB::transaction()` each `save()` is
one. Deleted models come back with their key (turn `full_snapshot_on_remove` on); the order and the references follow the
foreign keys of the database; pivots need a relation with a custom pivot class. It ignores the roles and the read scope.

## Integrity (hash chain)

- `integrity` chains the entries in the transaction of the changes: the heads are locked (`SELECT … FOR UPDATE`, sorted)
  before the first entry, +2 statements per transaction (+3 on SQLite); in auto-commit mode the entries and heads get a transaction
  of their own. Run `updateAuditSchema()` after enabling it.
- Isolation: PostgreSQL READ COMMITTED (default); MariaDB 11.6+ READ COMMITTED or `innodb_snapshot_isolation=OFF`;
  MySQL any level. MySQL, MariaDB, PostgreSQL and SQLite only. An audit table stored on another connection than its
  model (`storage_mapper`) is refused, and so are two storages with a chained audit table of the same name (schema
  update, integrity commands). A chained table stays chained: `updateAuditSchema()` refuses to turn its
  `integrity` off (to stop chaining it, seal it and keep a copy of its checkpoints and verification records, then drop
  its `hash`/`previous_hash` columns, its head and its rows of the verification table).
- `Persistence\Integrity\IntegrityManager`: `getChainedTables()`, `verify($auditTable, fromLastSeal: …)` →
  `IntegrityReport` (`isValid()`, `getViolations()`), `seal()`, `recordRedaction($auditTable, $id)` after a GDPR
  erasure (the chain is not rewritten); `recordVerification($report)` stores a verification record (signed with the
  signing key), `getLastVerification($auditTable)` reads the one that tells the state (a failure stays until a
  verification of the whole table passes), `getIntegrityStatus($auditTable, $entity)` the `IntegrityStatus` (state,
  last seal, entries written since), as the `Reader` does for the entities (`IntegrityStatusReaderInterface`). `RetentionPruner` deletes only the start of a chain (`prune` checkpoint).
- `CheckpointCreatedEvent` (core) is dispatched after each committed checkpoint: copy it outside the database. A listener that fails becomes a `CheckpointDispatchException` holding the stored checkpoint.
  auditor-laravel adds `audit:verify`, `audit:checkpoint` and `audit:integrity:keygen`.

## Several databases

Register an `AuditingService` (one hears the models of every connection) and one `StorageService` per audit connection. With more than
one `StorageService`, `storage_mapper` is **required** (otherwise `ProviderException`). Audits on another connection
are not atomic with the application transaction.

## What is NOT audited

A change that fires no model event is never audited:

- Query builder statements (`Model::query()->update([...])`, `$post->comments()->delete()`, `insert()`, `upsert()`),
  `DB::statement()` and raw SQL; `MassPrunable`; the parents touched through `$touches`; database cascades and triggers.
- `saveQuietly()`, `deleteQuietly()`…, `Model::withoutEvents()`, `WithoutModelEvents`.
  `direct_queries: 'warn'` finds the statements of these two lines, `'audit'` audits them (`docs/providers/eloquent/direct-queries.md`).
- `attach()` / `detach()` / `sync()` without a custom pivot model (`->using()`), and the extra columns of a pivot
  (`updateExistingPivot()`) in any case.
- Changes seen first by an observer that returns `false` from `created`, `updated` or `deleted`.
- Models with a composite primary key. A storage connection with a table prefix is not supported.
- Changes made while `$auditor->disableAuditing()` is in force or the model is disabled.

To find out why a change is not audited: `new Doctor($auditor, $models)->examine()` (`DH\Auditor\Provider\Eloquent\Diagnostic\Doctor`,
`audit:doctor` with auditor-laravel) and `$provider->getNotAuditedReason($model, $field)?->describe()`.

## Common mistakes

- Giving Eloquent and the connection two different Illuminate dispatchers: no pivot entries, and the transaction
  events are lost.
- Passing the Illuminate dispatcher to `new Auditor()`: it takes a Symfony `EventDispatcherInterface`.
- Putting `#[Ignore]` / `#[Mask]` / `#[DiffLabel]` on a PHP property for a model attribute: model attributes are
  not declared properties, so use the class-level form with `field:`.
- Putting SQL expressions in `ignored_columns` / `audited_columns`: they take attribute names (and, in
  `ignored_columns`, many-to-many relation names).
- Paginating entries to show N actions per page: use `transactions()` / `fetchTransactions()`.
- Calling `json_decode()` on `$entry->extraData`, or reading `$entry->transactionHash`.
- Reading `$payload['id']` in a `LifecycleEvent` listener that runs before the auditor's subscriber (default priority)
  with `batch_size` `'auto'` or `> 0`: buffered entries have no id yet (lower the priority, or set `batch_size: 0`).
- Registering several `StorageService`s without `storage_mapper`.
- Forgetting `updateAuditSchema()` after adding an audited model or a `root_resolver`.
- Not calling `$provider->reset()` between the jobs of a long-running worker.

## Documentation

Published docs (https://damienharper.github.io/auditor-docs/auditor-eloquent-provider):

- Quick start: https://damienharper.github.io/auditor-docs/auditor-eloquent-provider/getting-started/quick-start
- Configuration: https://damienharper.github.io/auditor-docs/auditor-eloquent-provider/providers/eloquent/configuration
- Attributes: https://damienharper.github.io/auditor-docs/auditor-eloquent-provider/providers/eloquent/attributes
- Schema, retention, snapshots and export: https://damienharper.github.io/auditor-docs/auditor-eloquent-provider/providers/eloquent/schema
- Services and workers: https://damienharper.github.io/auditor-docs/auditor-eloquent-provider/providers/eloquent/services
- Troubleshooting: https://damienharper.github.io/auditor-docs/auditor-eloquent-provider/troubleshooting
- Multi-database: https://damienharper.github.io/auditor-docs/auditor-eloquent-provider/providers/eloquent/multi-database
- Querying: https://damienharper.github.io/auditor-docs/auditor-eloquent-provider/querying
- Filters: https://damienharper.github.io/auditor-docs/auditor-eloquent-provider/querying/filters
- Entry: https://damienharper.github.io/auditor-docs/auditor-eloquent-provider/querying/entry
- Extra data: https://damienharper.github.io/auditor-docs/auditor-eloquent-provider/extra-data
- Laravel integration: https://github.com/DamienHarper/auditor-laravel
