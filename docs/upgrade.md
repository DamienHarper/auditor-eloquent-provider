---
description: "Upgrade notes of the auditor Eloquent provider between minor versions: behaviour changes and new APIs."
---

# Upgrading

> **What changes between minor versions of the Eloquent provider**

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
