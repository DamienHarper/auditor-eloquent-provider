---
description: "UPDATE and DELETE statements run without model event (query builder, relations, raw SQL, models saved quietly) on the tables of the audited Eloquent models: how the provider reports them with the direct_queries option, and its limits."
---

# Direct queries

> **Report the `UPDATE` and `DELETE` statements that change audited models without telling it**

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
connections, finds the ones that change an audited model behind its back, and reports them.

## ⚙️ The `direct_queries` option

| Value                | What is done with a direct query on the table of an audited model |
|----------------------|-------------------------------------------------------------------|
| `'ignore'` (default) | nothing: the statements are not looked at                         |
| `'warn'`             | a `warning` is logged once it has run, if it changed rows         |

```php
use DH\Auditor\Provider\Eloquent\Configuration;
use DH\Auditor\Provider\Eloquent\EloquentProvider;

$provider = new EloquentProvider(new Configuration(['direct_queries' => 'warn']));
$provider->setLogger($logger); // any PSR-3 logger; nothing is logged without it
```

A model can have its own `direct_queries`, which wins over the one of the provider, whichever is the stricter:

```php
$configuration = new Configuration([
    'direct_queries' => 'warn',
    'entities' => [
        Post::class => [],
        // recomputed in bulk every night, on purpose
        PageStatistics::class => ['direct_queries' => 'ignore'],
    ],
]);
```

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

## 🔎 What is reported

A statement is reported when all of these hold:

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
  table, or a purge of the database, is reported. Disable auditing around them (`Auditor::disableAuditing()`, or
  `$configuration->disableAuditFor(Post::class)`).
- **`EXPLAIN ANALYZE UPDATE …`** (PostgreSQL), which does run the statement, is not reported.
- **The literals between double quotes** are replaced in the logged `sql` on MySQL and MariaDB, where they are strings.
  SQLite also reads `"…"` as a string when no column has that name: these stay in the log. Write strings between single
  quotes, or bind the values.
- **A `beforeExecuting()` callback that runs a statement itself**, on the same connection, hides the one about to run: it
  is not reported.

## ⏱️ Cost

With `'ignore'` (the default) for the provider and every model, nothing is looked at. With `'warn'`:

- every statement run on a watched connection costs a test of its first letter (after its comments);
- an `UPDATE` or a `DELETE` is cut into tokens (once per SQL string, the last 100 are kept) and its table is looked up
  among those of the audited models;
- on an audited table only, it costs a look at the call stack (25 frames at most), which tells the models that save
  themselves.

No statement is added.
