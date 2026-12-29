---
description: "UPDATE and DELETE statements run without model event (query builder, relations, raw SQL, models saved quietly) on the tables of the audited Eloquent models: how the provider reports or audits them, the direct_queries options, their limits and their measured cost."
---

# Direct queries

> **Report or audit the `UPDATE` and `DELETE` statements that change audited models without telling it**

The provider hears the events of the models. A statement that changes their rows without these events is not audited:

```php
// the query builder of Eloquent, relations included
Post::query()->where('author_id', $id)->update(['published' => false]);
$post->comments()->delete();

// the query builder of Laravel, or SQL run on the connection
DB::table('posts')->where('created_at', '<', $date)->delete();
DB::statement('UPDATE posts SET published = 0');

// a model saved without its events
$post->saveQuietly();
```

These are **direct queries**. With the `direct_queries` option, the provider looks at the statements of the Laravel
connections, finds the ones that change an audited model behind its back, and reports each one or audits the rows it changes.

## ⚙️ The `direct_queries` option

| Value                | What is done with a direct query on the table of an audited model |
|----------------------|-------------------------------------------------------------------|
| `'ignore'` (default) | nothing: the statements are not looked at                         |
| `'warn'`             | a `warning` is logged once it has run, if it changed rows         |
| `'audit'`            | each row it changes gets an entry, as if a model had changed it   |

```php
use DH\Auditor\Provider\Eloquent\Configuration;
use DH\Auditor\Provider\Eloquent\EloquentProvider;

$provider = new EloquentProvider(new Configuration([
    'direct_queries' => 'audit',
    'direct_queries_max_rows' => 1000,          // default
    'direct_queries_unsupported' => 'throw',    // default; 'log' runs such a statement without audit
]));
$provider->setLogger($logger); // any PSR-3 logger; nothing is logged without it
```

| Option                       | Default   | Used with `'audit'` |
|------------------------------|-----------|---------------------|
| `direct_queries_max_rows`    | `1000`    | rows a statement may change; above, the statement [cannot be audited](#-statements-that-cannot-be-audited) |
| `direct_queries_unsupported` | `'throw'` | `'throw'`: a statement that cannot be audited is refused; `'log'`: it runs without audit and a `warning` is logged if it changed rows |

### Model by model

A model can have its own `direct_queries`, in the configuration or with `#[Auditable(directQueries: 'audit')]` (the
configuration wins). It wins over the one of the provider, whichever is the stricter:

```php
$configuration = new Configuration([
    'direct_queries' => 'warn',
    'entities' => [
        Post::class => [],
        // recomputed in bulk every night, on purpose
        PageStatistics::class => ['direct_queries' => 'ignore'],
        // never changed without entries
        Invoice::class => ['direct_queries' => 'audit'],
    ],
]);
```

When several models share a table, the strongest mode among them applies to the statements that do not come from an
Eloquent query (`'audit'`, then `'warn'`, then `'ignore'`). The two other options are the same for every model.

The statements are watched when the option of the provider, or the one of a model, is not `'ignore'` at the time the
auditing service is registered: a model given to `setEntities()` later does not start the watch by itself.

Call `setLogger()` before or after `registerAuditingService()`, which starts the watch.

## 📣 The warning

The warning goes to the logger of the provider, once the statement has run:

```
A direct {type} statement on "{table}" changed rows of {entities} without model event: its changes are not audited.
```

| Context key | Value |
|-------------|-------|
| `type`      | `UPDATE` or `DELETE` (a `TRUNCATE` is a `DELETE`, a soft delete is an `UPDATE`) |
| `table`     | the table written to, lowercase, without quotes (with its database or schema when written so) |
| `entities`  | the audited models stored in that table, comma-separated; only the model of the query when it comes from Eloquent |
| `rows`      | the number of rows the database says it changed, `null` when it is [not known](#rows-not-known) |
| `sql`       | the statement, with `?` for its literals (strings, numbers) and without its comments; the values bound to it are not logged |

A statement that fails or changes no row is not reported.

Use it to find the code that changes audited data without the events, before deciding whether to rewrite it (load the
models and save them) or to accept that it is not audited.

With `'audit'`, the statements that [could not be audited](#-statements-that-cannot-be-audited) are logged with one more
key, `reason`.

### Rows not known

`rows` is `null`, and the statement is reported even if it changed nothing, for:

- a statement that is not read further: several tables (`UPDATE … JOIN`), `UPDATE … FROM`, `DELETE … USING`, a CTE
  (`WITH …`), several statements in one string, `TRUNCATE`;
- `DB::unprepared()`;
- a statement with a `RETURNING` clause on SQLite;
- a persistent PDO connection (`PDO::ATTR_PERSISTENT`);
- a statement run again by Laravel on a new connection, after the former one was lost;
- a statement that a `beforeExecuting()` callback of the application rewrote (a comment added around it is fine).

On MySQL and MariaDB, an `UPDATE` that writes the values the rows already hold changes no row, unless the connection sets
`PDO::MYSQL_ATTR_FOUND_ROWS`. PostgreSQL and SQLite count every row the condition selects.

## 📝 Auditing the changes

With `'audit'`, a direct query on the table of an audited model runs in four steps:

1. the rows it is about to change are read, with its own condition (`SELECT … WHERE <its WHERE> FOR UPDATE`, with its
   `ORDER BY` and `LIMIT` on MySQL, MariaDB and SQLite), and locked until the end of the transaction (no `FOR UPDATE` on
   SQLite, which locks the whole database for writing);
2. the statement runs;
3. for an `UPDATE`, the rows are read again by key (500 per statement, `FOR UPDATE` too); for a `DELETE`, only when the number of rows it
   deleted is not the number of rows read (`DELETE IGNORE`, a trigger): those still there get no entry;
4. each row changed gives an entry, written with those of the models when the database transaction is committed.

The entries are those a model would have given: same diff format, casts (two values equivalent for a cast are no
change), labels, masks, ignored and allowlisted columns, roots, `full_snapshot_on_remove`, blame, `extra_data`,
integrity chain and `batch_size`. They are marked in their diffs:

```json
{"source": {"id": 1, "class": "App\\Models\\Post", "label": "New title", "table": "posts"},
 "changes": {"title": {"old": "Old title", "new": "New title"}},
 "direct": true}
```

`Entry::isDirect()` (auditor 5.4) tells them apart.

- **A soft delete** (`deleted_at` set by the statement) is a `remove` entry with `{"soft_delete": true}` in its
  `extra_data`, as the one of a model. When the statement changes other columns too, an `update` entry holds them. A
  restoration is an `update`.
- **The `updated_at`** that Laravel adds to a query is left out of the entry, unless nothing else changed (`touch()`).
- **The models described** are new instances filled with the rows (`newFromBuilder()`), without events: no `retrieved`
  observer runs. A label or a root that reads a relation queries it, one query per row and relation.
- **The columns ignored by the `ignored_columns_resolver`** are left out, as for a model.

**Transactions.** A statement run outside of a transaction runs in one, opened and committed around it, so that its
changes are never committed without their entries: the listeners of the transaction events hear it. Inside a transaction,
its entries share the transaction id of the other changes, and are dropped if the transaction, or the nested one the
statement ran in, is rolled back. If the statement ran but its changes could not be recorded (a `root_resolver` that
throws, a read that fails), the exception is thrown, and the transaction can no longer be committed even if you catch
it: its `commit()` rolls back and throws. Rolling back the nested transaction the statement ran in lifts that.

**In tests** wrapped in a transaction (`RefreshDatabase`, `DatabaseTransactions`), the entries are written right away, as
those of the models.

## 🚫 Statements that cannot be audited

With `direct_queries_unsupported: 'throw'`, these statements are refused: an `UnauditableQueryException` is thrown (its
`table`, `entities` and `reason` tell why) and nothing they changed is committed. With `'log'`, they run without audit,
and a `warning` tells it once they have run, if they changed rows:

```
A direct {type} statement on "{table}" changed rows of {entities} without model event and could not be audited ({reason}): it ran without audit.
```

Refused before anything is read, with the exception itself:

- the statements that are not read further: several tables (`UPDATE … JOIN`, multi-table `DELETE`), `UPDATE … FROM`,
  `DELETE … USING`, a CTE (`WITH …`), several statements in one string, `TRUNCATE`, a row assignment
  (`SET (a, b) = …`). A query builder `update()` or `delete()` with a `join()` is one of them on MySQL and MariaDB;
- `DB::unprepared()`, and any statement on a persistent PDO connection (`PDO::ATTR_PERSISTENT`);
- an `UPDATE` that changes the key of the rows, and any statement on a model without a single primary key;
- `UPDATE ONLY` and `DELETE FROM ONLY` (PostgreSQL), `UPDATE OR REPLACE` (SQLite);
- a `RETURNING` clause on SQLite outside of a transaction;
- another database than MySQL, MariaDB, PostgreSQL and SQLite.

Refused by what the rows tell. Laravel wraps any exception thrown while a statement runs: catch
`Illuminate\Database\QueryException`, whose `getPrevious()` is the `UnauditableQueryException`:

- a statement that changes more than `direct_queries_max_rows` rows, refused before it runs;
- a statement on a table where the key of the model does not identify the rows: no such column, or several rows with
  the same value (a composite key that the model does not tell);
- a statement run by `DB::select()` (to read its `RETURNING` clause) outside of a transaction, on a connection with a
  read server of its own: Laravel runs it there. Run it in a transaction;
- a statement that changed more rows than were read: another transaction made rows match its condition in between. It is
  rolled back outside of a transaction; inside one, that transaction can no longer be committed. Run it again. With
  `'log'`, the rows that were read are audited, and the `warning` says that the others are not.

To run such a statement on purpose, disable auditing for its models first
(`$provider->getConfiguration()->disableAuditFor(Post::class)`), and enable it back afterwards.

## 📡 The `DirectQueryEvent`

Once a statement has run, with `'warn'` or `'audit'`, a `DirectQueryEvent` is dispatched on the event dispatcher of the
auditor (the Symfony one, not the one of Laravel), to count these statements or to send them to a monitoring tool:

```php
use DH\Auditor\Provider\Eloquent\Auditing\DirectQuery\DirectQueryEvent;
use DH\Auditor\Provider\Eloquent\Auditing\DirectQuery\DirectQueryOutcome;

$auditor->getEventDispatcher()->addListener(DirectQueryEvent::class, static function (DirectQueryEvent $event): void {
    if (DirectQueryOutcome::Audited !== $event->outcome) {
        // $event->table, $event->entities, $event->reason, $event->sql (with its literals)
    }
});
```

| Property | |
|---|---|
| `connection` | the Laravel connection that ran it |
| `sql` | the statement as run, **with its literals**: do not log it as is where they may be secrets |
| `table`, `entities` | the audited table it writes to, and the audited models stored there |
| `outcome` | `Reported` (`'warn'`: a warning was logged if it changed rows), `Audited` (`'audit'`: its changes are recorded), `NotAudited` (`'audit'` with `direct_queries_unsupported: 'log'`: it could not be audited, or not entirely) |
| `reason` | why it could not be audited, with `NotAudited` |
| `changes` | the number of rows whose changes are recorded |

- `Audited` tells that the changes are recorded, not that the entries are written: they are written when the transaction
  is committed, and not at all when it is rolled back.
- A statement that fails, or that is refused, dispatches no event.
- The event is dispatched after the statement ran, inside the transaction of the application when there is one (after
  the commit of its own transaction otherwise): a listener that throws makes the call fail, but does not undo the
  statement.

## 🔎 What is reported

A statement is reported, or audited, when all of these hold:

1. it is an `UPDATE`, a `DELETE` or a `TRUNCATE`, or a statement starting with a CTE (`WITH …`) that holds an `UPDATE`
   or a `DELETE`;
2. it is run through a Laravel connection: one of the auditing services, or any connection of the `DatabaseManager` of
   Laravel, those opened later included;
3. it writes to the table of an audited model: a model stored on that connection, or the model of the Eloquent query
   that runs it (`Post::on('other')->update(…)`). For a statement that writes to several tables, every table it
   mentions counts;
4. it is not run by an audited model that saves, deletes, restores or increments itself with its events;
5. it changes a column the provider audits: an `UPDATE` that only sets ignored columns (`ignored_columns`,
   `#[Ignore]`, columns out of `audited_columns`) is left alone, as the same change saved by a model would be. The
   `updated_at` that Laravel adds to a query does not count;
6. auditing is enabled, for the provider and for the model (`isAudited()`), and the `direct_queries` of the model is not
   `'ignore'`.

These are reported, although a method of a model runs them:

- `saveQuietly()`, `updateQuietly()`, `deleteQuietly()`, `Model::withoutEvents()`, the `WithoutModelEvents` trait of the
  seeders;
- the timestamps of the parents a model touches (`$touches`), and the models deleted by `MassPrunable`;
- a query run by an observer or a listener of a model.

## ⚠️ Limits of the detection

- **Statements not run through a Laravel connection are not seen**: a PDO used directly (`DB::getPdo()->exec()`), another
  database client, a stored procedure (`CALL`), a trigger, or a foreign key `ON DELETE CASCADE` / `ON UPDATE CASCADE`.
- **`INSERT` statements are not looked at** (`insert()`, `insertUsing()`, `Model::query()->insert()`), nor `upsert()`,
  `insertOrIgnore()`, `REPLACE` and `MERGE`.
- **The join tables of many-to-many relations are not watched**, nor any model that extends `Pivot`: `attach()` and
  `updateExistingPivot()` without `->using()` are not reported.
  [`Doctor`](../../troubleshooting.md) finds the relations without a pivot class.
- **An event that does not reach the auditor is not detected**: when an observer returns `false` from `updated` or
  `deleted`, the model did save itself, and nothing is reported.
- **The tables are recognized by their name**: through a view, a synonym or a name built at run time by the database
  (dynamic SQL), a statement is not recognized. A quoted name containing a dot is not supported.
- **Several models on one table**: a statement that does not come from an Eloquent query is reported with all of them.
- **A model that names its table at run time** (`setTable()`) is only known by the table of a new instance.
- **The `ignored_columns_resolver` is not applied**: it depends on the values of each model.
- **The statement is not parsed by a SQL parser**: it is cut into tokens (words, quoted names, string literals,
  comments, parameters), which is enough to find the table and the clauses of the statements of Laravel and of most
  statements written by hand, on MySQL, MariaDB, PostgreSQL and SQLite. A statement too unusual to be read is reported
  with the first audited table it mentions.
- **Migrations and database cleaners** run their statements on the same connections: a migration that updates an audited
  table, or a purge of the database, is reported; with `'audit'`, it is audited or refused. Disable auditing around them (`Auditor::disableAuditing()`, or
  `$configuration->disableAuditFor(Post::class)`).
- **`EXPLAIN ANALYZE UPDATE …`** (PostgreSQL), which does run the statement, is not reported.
- **The literals between double quotes** are replaced in the logged `sql` on MySQL and MariaDB, where they are strings.
  SQLite also reads `"…"` as a string when no column has that name: these stay in the log. Write strings between single
  quotes, or bind the values.
- **A `beforeExecuting()` callback that runs a statement itself**, on the same connection, hides the one about to run: it
  is not reported.

## ⚠️ Limits of the audit

- **Rows changed by another transaction between the read and the statement.** The rows read are locked, but a row that
  starts to match the condition in between (inserted, or changed, by a transaction committed meanwhile) can be changed by
  the statement: under `READ COMMITTED` (the default of PostgreSQL) mostly. It is found when the statement changes more
  rows than were read (see above). It is not when the numbers happen to agree (MySQL does not count the rows that kept
  their values), nor for an `UPDATE` or a `DELETE` on SQLite with a `RETURNING` clause.
- **An `ORDER BY … LIMIT` without a total order** may select other rows in the read than in the statement: order by a
  unique column. A condition that changes at each evaluation (`RAND()`, `NOW()` with microseconds) has the same problem.
- **What the database changes by itself** gives no entry: `ON DELETE CASCADE` and `ON UPDATE CASCADE` on the rows of other
  tables, triggers. A column of the updated rows changed by a trigger or `ON UPDATE CURRENT_TIMESTAMP` does show, as a
  change of the statement.
- **Two more statements and locks held longer**: the rows are locked from the first read to the end of the transaction,
  and the reads are visible in the query log, in `DB::listen()` and in the tools built on it.
- **Two processes writing on SQLite**: a transaction that reads before it writes can fail at once with
  `database is locked` when another one wrote in between, whatever the `busy_timeout`. Begin such transactions with
  `BEGIN IMMEDIATE` (`transaction_mode` option of the connection, Laravel 12).
- **Several models on one table**: a statement that does not come from an Eloquent query is audited as the first of them
  in the configuration whose mode is `'audit'`, unless its `newFromBuilder()` picks another class for a row (single table
  inheritance).
- **A connection lost while the statement runs** outside of a transaction: Laravel opens a new one and runs it again, and
  it is audited. With Laravel 11, which does not tell that it opened a new connection, it is not: the `warning` above is
  logged, even with `'throw'`.
- **A `beforeExecuting()` callback that rewrites the statement**, registered after the auditor: adding something around
  it (a comment) is fine, any other change makes it impossible to audit. It is then known once it has run: it is logged,
  and with `'throw'` its transaction can no longer be committed.
- **A transaction begun with SQL** (`DB::statement('BEGIN')`, or on the PDO) is not known to Laravel: the entries are
  written right after the statement, and rolled back with it. After a failure, roll it back yourself.
- **Memory**: the rows read (two copies for an `UPDATE`) and their models are kept until the statement is described, which
  is what `direct_queries_max_rows` bounds. A statement with its own `LIMIT` is read up to that limit before it is
  refused.

## ⏱️ Cost

With `'ignore'` (the default) for the provider and every model, nothing is looked at. Otherwise:

- every statement run on a watched connection costs a test of its first letter (after its comments);
- an `UPDATE` or a `DELETE` is cut into tokens (once per SQL string, the last 100 are kept) and its table is looked up
  among those of the audited models;
- on an audited table only, it costs a look at the call stack (25 frames at most), which tells the models that save
  themselves.

`'warn'` adds no statement. With `'audit'`, a direct query costs one `SELECT` for a `DELETE`, two for an `UPDATE`, plus the
entries, as for the models.

Measured with `benchmarks/DirectQueryBench.php` (`composer bench:direct-queries`), 500 posts, `batch_size: 'auto'`, PHP 8.4,
mode of 5 iterations, in a cloud container (MySQL 8.4 and PostgreSQL 17 in Docker on the same host, a noisy machine: ±5 to
20 %, up to 35 % for the times under 1 ms):

| Scenario (500 rows)                       | Mode     | SQLite (memory) | MySQL 8.4 | PostgreSQL 17 |
|-------------------------------------------|----------|----------------:|----------:|--------------:|
| one `UPDATE` of the 500 posts             | `ignore` |          0.3 ms |    5.5 ms |        3.5 ms |
|                                           | `warn`   |          0.5 ms |    6.0 ms |        3.5 ms |
|                                           | `audit`  |         24.6 ms |   45.6 ms |       48.4 ms |
| one `DELETE` of the 500 posts             | `ignore` |          0.1 ms |    2.2 ms |        1.3 ms |
|                                           | `warn`   |          0.2 ms |    2.3 ms |        1.6 ms |
|                                           | `audit`  |         18.5 ms |   33.4 ms |       37.1 ms |
| 500 single-row `UPDATE`, one transaction  | `ignore` |         20.5 ms |  222.2 ms |      307.3 ms |
|                                           | `warn`   |         48.5 ms |  255.7 ms |      377.7 ms |
|                                           | `audit`  |        110.8 ms |  778.0 ms |       1057 ms |
| 500 models saved, one transaction         | `ignore` |         64.3 ms |  366.9 ms |      442.9 ms |
|                                           | `warn`   |         73.5 ms |  383.8 ms |      411.6 ms |
|                                           | `audit`  |         71.6 ms |  431.6 ms |      406.3 ms |

- **Auditing a bulk statement** costs 0.04 to 0.09 ms per row: far more than the statement alone, about eight times less
  than saving the 500 models one by one on MySQL and PostgreSQL.
- **A single-row statement** costs 0.2 ms more on SQLite, 1.1 to 1.5 ms more on MySQL and PostgreSQL: two reads.
- **`'warn'`** costs about 0.06 ms per statement reported, most of it to write the warning.
- **The models saved** cost about 0.02 ms more each on SQLite; on the servers, the difference is within the noise.

For a bulk processing where that matters, set `direct_queries` to `'ignore'` or `'warn'` for its models, or disable auditing
for them around it.
