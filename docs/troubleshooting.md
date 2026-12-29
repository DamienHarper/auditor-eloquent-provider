---
description: "Find out why a change of an Eloquent model is not audited: the Doctor of the provider, what it checks, what it cannot see, and the usual reasons."
---

# Troubleshooting

> **Why is this change not audited?**

With Laravel, run the `audit:doctor` command of
[auditor-laravel](https://damienharper.github.io/auditor-docs/auditor-laravel/): it shows what this page describes, for
the models of the application.

## 🩺 The Doctor

`Doctor` looks for what prevents changes from being audited, and writes nothing to the database:

```php
use DH\Auditor\Provider\Eloquent\Diagnostic\Doctor;

$doctor = new Doctor($auditor, [Post::class, Comment::class]);

foreach ($doctor->examine() as $check) {
    foreach ($check->findings as $finding) {
        echo $check->label, ' ', $finding->severity->name, ': ', $finding->message, PHP_EOL, $finding->advice, PHP_EOL;
    }
}
```

The second argument lists the models of the application, audited or not. Eloquent has no list of its models: without it,
only the configured ones are checked.

| Check | Problems reported |
|---|---|
| Auditor | Auditing disabled, for everything or for the provider; no listener storing the entries |
| Services | No auditing or storage service, several storage services without a `storage_mapper` |
| Model events | No event dispatcher, events muted, dispatcher replaced after the auditor listened to it |
| Audited models | None, classes that do not exist or are not models, pivots, subclasses of an audited model left out; the models given that are not audited are listed |
| Database connections | Connections whose transactions the auditor does not hear, connections not configured |
| Auditing attributes | `#[Auditable]` on a model that the provider was not given; attributes whose class does not exist (`use DH\Auditor\Attribute\Auditable;` forgotten), which PHP ignores |
| Audited fields | Models without any audited column, unknown columns in `audited_columns` |
| Many-to-many relations | Relations without a pivot class (`->using()`), whose changes fire no event |
| Audit tables | Missing or without all their columns, still chained with `integrity` off, chained on another connection than the model, stored on a connection with a table prefix |

An **error** means that changes are not audited or cannot be written, a **warning** that some are likely left out by
mistake, a **note** (`Severity::Info`) recalls a choice of the configuration.

`$finding->models` names the models a finding is about, none when it is about the whole setup; `$finding->concerns(Post::class)`
tells whether it matters to one of them.

### One model

```php
[$model] = $doctor->resolveModel('Post');   // a class name, or a short name when it is unique
$report = $doctor->report($model);

$report->reason?->describe();   // why the model is not audited, null when it is
$report->fields;                // NotAuditedReason of each column, null when it is audited
$report->relations;             // whether the changes of each many-to-many relation are audited
$report->lastEntry;             // date of the last entry
```

### What it cannot see

- **The code that makes the changes**: query builder statements, `saveQuietly()`, `withoutEvents()`, an observer that
  returns `false`… See the [limitations](providers/eloquent/index.md#-limitations) of the provider, and the
  [`direct_queries`](providers/eloquent/direct-queries.md) option, which reports such statements when they run, or audits them.
- **The relations without a return type**: a many-to-many relation is only found when its method declares `BelongsToMany`,
  `MorphToMany` or a subclass, and needs no argument. The method is called, on a new model, to read its pivot class.
- **The changes that one object ignores**: the `ignored_columns_resolver` depends on the values of a model.
- **Whether an entry can really be written**: it reads the audit tables, it does not try the rights of the database user
  on them.
- **Another process**: it checks the configuration of the process it runs in (a cached configuration, another
  environment or a queue worker started before a deployment may differ).

## 💡 Usual Reasons

| What happens | What to do |
|---|---|
| The model is not in the `entities` option | List it. `#[Auditable]` alone is not enough: the provider reads the attributes of the models it is given (auditor-laravel finds them) |
| `#[Auditable]` is there, and ignored | Import it: `use DH\Auditor\Attribute\Auditable;` |
| The change is made by a query, or without events | Load the models and save them (see the [limitations](providers/eloquent/index.md#-limitations)); [`direct_queries: 'warn'`](providers/eloquent/direct-queries.md) finds these queries, `'audit'` audits them |
| The changes of a many-to-many relation are missing | Name a pivot class with `->using()` |
| Only the changes made in a transaction are missing | Give the connection the event dispatcher of the models |
| Only one model is missing entries, and it has an observer | No method of the observer should return `false` |
| Some fields are missing from the entries | `$provider->getNotAuditedReason($post, 'field')?->describe()` |
| Saving a model fails since it is audited | Its audit table is missing: `SchemaManager::updateAuditSchema()` |
