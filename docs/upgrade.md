---
description: "Upgrade notes of the auditor Eloquent provider between minor versions: behaviour changes and new APIs."
---

# Upgrading

> **What changes between minor versions of the Eloquent provider**

## ⬆️ Upgrading to 1.4

1.4 needs `damienharper/auditor` 5.4 and no schema change.

### Behaviour changes

- **A transaction that ends without event** (connection lost or replaced: `server has gone away`, `DB::reconnect()`,
  `DB::purge()`) no longer leaves its changes to the next one: they were written as audit entries although they had never
  been committed.
- **An observer that returns `true` from `updating`** no longer hides the update from the auditor: Laravel stops at the
  first answer, and the update was not audited. From `deleting`, the entry lost its soft delete mark, its snapshot
  (`full_snapshot_on_remove`) and the roots that its relations no longer gave.
- **Several auditing services** no longer audit each change once per service.
- **A model saved by a `LifecycleEvent` or a `TransactionCommitting` listener** during the commit of a transaction is
  audited with that commit, instead of with the next change of the connection.

### New

- `blame_origin` and `BlameOriginFilter` take `BlameOrigin::Agent`: the changes made by the tools of AI agents, written
  in a `BlameContext::agent()` context.
- `Reverter` reverts whole actions (see [Reverting an action](providers/eloquent/revert.md)); auditor-laravel adds the
  `audit:revert` command.
- `Diagnostic\Doctor` tells why changes are not audited, model by model, and
  `EloquentProvider::getNotAuditedReason()` why a model or a field is not (see [Troubleshooting](troubleshooting.md)).
- The [limitations](providers/eloquent/index.md#-limitations) of the provider are all listed.
- `direct_queries: 'warn'` reports the `INSERT`, `UPDATE` and `DELETE` statements that change audited models without model event
  (query builder, relations, raw SQL, `saveQuietly()`…), and `direct_queries: 'audit'` audits the rows they change, for
  every model or model by model (`#[Auditable(directQueries:)]`, or the option of the model): see
  [Direct queries](providers/eloquent/direct-queries.md). The default, `'ignore'`, changes nothing. With `'audit'`, a
  statement that cannot be audited is refused (`direct_queries_unsupported`).

## ⬆️ Upgrading to 1.3

1.3 needs `damienharper/auditor` 5.3. The schema only changes when [integrity](providers/eloquent/integrity.md) is
turned on (it is off by default): then update the audit tables (`SchemaManager::updateAuditSchema()`, or
`audit:schema:update` with auditor-laravel), which adds the hash columns to the chained audit tables and creates the
tables of the chain heads, the checkpoints and the verification records.

### New

- Verifiable integrity: hash chain per audit table, signed checkpoints, `IntegrityManager` (`verify()`, `seal()`,
  `recordVerification()`…), see [Integrity](providers/eloquent/integrity.md).
- `Reader` implements the core `IntegrityStatusReaderInterface`: the integrity status of each chained table, as the
  last verification record left it.

### Before turning integrity on

- **Isolation level**: PostgreSQL needs `READ COMMITTED` (its default), MariaDB 11.6 and later `READ COMMITTED` or
  `innodb_snapshot_isolation=OFF` (see [Isolation level](providers/eloquent/integrity.md#isolation-level)).
- **ext-sodium** is needed to sign and verify.

## ⬆️ Upgrading to 1.2

1.2 needs `damienharper/auditor` 5.2 and no schema change: update the packages, then check the points below.

### Behaviour changes

- **`batch_size` defaults to `'auto'`** (it was `0`): the audit entries of a database transaction are written with
  multi-row `INSERT` statements, by 500, unless a `LifecycleEvent` listener runs after the auditor's subscriber, the
  subscriber is not listening, or another storage provider stores the entries; they are then written one by one, as
  before. `Configuration::getBatchSize()` returns `500` for `'auto'`, `isBatchSizeAuto()` tells it from a set value. A listener that runs before the subscriber (any priority above `AuditEventSubscriber::PRIORITY`, the
  default `0` included) no longer finds the `id` in the payload: give it a lower priority, or set `batch_size` to `0`
  (see [Batch INSERT](providers/eloquent/configuration.md#-batch-insert)).
- **`Query::iterate()`** reads the rows by batches of 1,000 instead of one statement when the order ends with the id
  (the default order does), on SQLite, MySQL, MariaDB and PostgreSQL: rows written while the iteration runs can be read
  too; run it in a `REPEATABLE READ` transaction for a fixed view (see
  [Executing a Query](querying/index.md#-executing-a-query)).
- **`Query::count()`** lets a database error through (a missing audit table, for example) instead of returning `0`.

### New

- `Query::transactionsAfter()` reads the page of transactions after a `TransactionSummary`, at the cost of the page
  instead of the offset (see [Pages of transactions](querying/index.md#pages-of-transactions)).
- `Reader::find()` reads the criteria of auditor 5.2: `origins`, `anonymous`, `impersonated` / `impersonatorId`,
  `fieldValues` and `extraData`; the `Reader` implements the core `AuditStatisticsInterface`: `count()` and
  `countActionsByDay()` count the entries and the actions with the same criteria (see
  [Provider-agnostic reading](querying/index.md#-provider-agnostic-reading-find)).
- `FieldValueFilter` keeps the entries that changed a field from or to a value (see
  [FieldValueFilter](querying/filters.md#-fieldvaluefilter)).
