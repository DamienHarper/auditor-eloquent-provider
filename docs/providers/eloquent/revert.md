---
description: "Revert a whole action with the Eloquent provider: the Reverter service, models deleted together, soft deletion, pivots, foreign keys, and the limits."
---

# Reverting an action

> **Put back everything that one transaction changed**

`Reverter` reverts a transaction from its audit entries: the models it created are deleted, the ones it deleted are
created again with their key, the columns and the many-to-many links it changed are put back, all of it or nothing. The
plan, the conflicts and the obstacles are described in
[Reverting an action](https://damienharper.github.io/auditor-docs/auditor/concepts/revert); this page covers what is
specific to Eloquent. In a Laravel application, auditor-laravel gives the `audit:revert` command.

## ⚡ Usage

```php
use DH\Auditor\Exception\RevertException;
use DH\Auditor\Provider\Eloquent\Persistence\Revert\Reverter;
use DH\Auditor\Revert\ConflictStrategy;

$reverter = new Reverter($provider);        // the EloquentProvider

$plan = $reverter->plan($transactionId);    // reads only: operations, obstacles, notices

try {
    $reverter->revert($transactionId, ConflictStrategy::Refuse, $plan->fingerprint()); // this plan, or nothing
} catch (RevertException $exception) {
    foreach ($exception->plan->obstacles as $obstacle) {
        $logger->warning($obstacle->message);
    }
}

$post->refresh();                           // a model loaded before is out of date
```

`findAgentRun($run)` returns the transactions written by a run of an AI agent, to give to `plan()` or `revert()`.
`getEntries($transactionIds)` returns all their entries: compare them with what the current user can read before
offering them the revert, which ignores the roles and the read scope.

> [!IMPORTANT]
> The unit is the database transaction. Outside of `DB::transaction()`, each `save()` is a transaction of its own, with
> its own id: wrap what belongs together in a transaction to revert it together, or give all the ids.

## ⚙️ How it works

- The changes go through Eloquent, in one database transaction, on models read again with their rows locked
  (`SELECT … FOR UPDATE`) before anything else is read: the observers and the model events of the application run. A
  listener that returns `false` or throws an exception prevents the whole revert: it is a `Rejected` obstacle, with the
  message of the exception as its reason. A `PDOException` and the errors of PHP are thrown as they are.
- The raw values of the columns are written, without the mutators, the casts nor `$fillable`.
- `updated_at` is left to Eloquent. It is written as it was only on a model created again.
- The order of the creations and of the deletions follows the **foreign keys of the database**, which also tell the
  references to a row that does not exist any more, and the rows that refer to a model to delete. Without foreign keys,
  none of this is checked.
- When models refer to each other, no order works: the plan has an `update` that empties a nullable reference before the
  deletions, or fills it after the creations. A soft deleted model keeps its row, so its nullable references to the
  models really deleted are emptied too, and its links to them removed; one that is mandatory, or not audited, prevents the revert
  (`Referenced`).
- A generated key is written as it was. The auto-increment or the sequence does not move. A generated column
  (`storedAs()`, `virtualAs()`) is left to the database.
- What can be deleted first is: a model that the action replaced by another one with the same unique value comes back.

## 🗑️ Deleted models

With [`full_snapshot_on_remove`](configuration.md), the `remove` entry holds every audited column of the model: this is
what the reverter reads. Without it, the values are rebuilt from the entries of the model since its creation, or since
its snapshot; a model older than its audit entries cannot be created again, and `created_at`, which Eloquent writes after
the `creating` event, becomes the date of the revert.

A soft deleted model is restored, and reverting the creation of a model that uses `SoftDeletes` soft deletes it.

## 🔗 Links

The links made or removed through a relation with a [custom pivot class](index.md) are put back through the same relation
(`attach()`, `detach()`). The other columns of the pivot table are not audited: they are not put back, and the plan tells
it. A pivot model saved by the application itself does not tell its relation: its link cannot be reverted, nor can the one
of a relation whose related key is not the key of the related model.

## 🚧 Limits

They add to the [limits that do not depend on the provider](https://damienharper.github.io/auditor-docs/auditor/concepts/revert#-limits).

- A nullable column that no audit entry mentions was empty when the model was created: it comes back `null`, not with the
  default value of the model (`$attributes`), and the plan tells it (`UnknownState`). A column with a default value **in
  the database** takes that value instead, and the plan tells it too: the entries of a creation leave out both the
  columns that were null and the ones that the application did not give.
- A column whose default value is in the database, given an explicit `null` at the creation, looks like one that the
  database filled: the entry of the creation tells neither (a snapshot does).
- A column that the database filled with its default value, and that the application changed before it read the model again
  (`Order::create([…])`, then `update()` on the same instance), is not put back (`UnreadableValue`): Eloquent does not
  know that value, its entry holds `null`.
- In a model created again, a column cast to `object` keeps its empty objects with `full_snapshot_on_remove` only. Without
  it, the entries do not tell `{}` from `[]` inside a document: it comes back as `[]`, and the plan tells it.
- A model whose audit is disabled is an obstacle (`Unsupported`): the revert would leave no trace. So is one that is not
  audited any more, or whose class was renamed or removed since, when its entries are read with the ones of another model of the same table. When its audit table is not read any more, nothing
  tells that it was part of the action.
- The listeners of `creating` and `saving` run on a model created again, and may fill what the plan does not hold, but
  they do not replace the values of the plan. On the update of an existing model, they have the last word.
- A pair linked several times by the same table (no unique key) is not unlinked when it has more rows than the action
  wrote: nothing tells which one to delete (`Unsupported`). Rows deleted together come back as one.
- **Without foreign keys in the database, references are not checked**: a model that others refer to can be deleted, and
  one can come back with a reference to a model that does not exist any more.
- A time with a time zone (`timeTz()`) is compared as a text: given without its seconds or its offset, it is taken for a
  value changed since.
- A JSON column with a [`#[DiffLabel]`](attributes.md) resolver is not put back (`UnreadableValue`): its entries may mix
  the document and its label.
- The mutators and the casts do not run, nor does `$fillable`: the raw values of the columns are written.
- The other columns of a pivot table are not put back; a pivot saved by the application itself, or a relation with a
  custom related key, cannot be reverted.
- Without `full_snapshot_on_remove`, `created_at` becomes the date of the revert.
- Rows deleted **by the database** (`cascadeOnDelete()`), by the query builder or by `deleteQuietly()` are not audited:
  they do not come back. The last two do when [`direct_queries`](direct-queries.md) was `'audit'`.
- [Masked](attributes.md) and ignored columns are not put back: in a model created again, they are empty or have the
  default value of the model or of the database; a mandatory one without default prevents the model from being created
  again, even when a listener of `creating` would fill it.
- The `ignored_columns_resolver` is not asked about a deleted model: a column that it ignores today comes back with the
  value of the audit entries, when they hold one.
- The transactions reverted together must belong to one connection.
- An action that exchanged unique values between two models, or that deleted a model and gave its unique value to one that
  another row then refers to, is refused by the database: no order of the queries allows it.
- Call `revert()` outside of a transaction that already read something, on MySQL and MariaDB: with their default
  isolation level (`REPEATABLE READ`), it would not see what was committed since that first read.
- Entries written before the schema v2 are refused.
- On SQL Server, a model with an `IDENTITY` column cannot be created again with its key.
