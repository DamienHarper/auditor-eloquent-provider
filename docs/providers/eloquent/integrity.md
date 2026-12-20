---
description: "Verifiable integrity of the Eloquent audit tables: hash chain written in the audited transaction, signed checkpoints, verification, retention and erasure of chained entries."
---

# Integrity

> **Tell a modified, deleted or inserted audit entry from the ones auditor wrote**

With the `integrity` option, each entry of an audit table carries the hash of its content and the hash of the entry
before it: the entries of the table form a chain. The verification recomputes every hash and finds a modified entry, a
deleted one (in the middle or at the end of the table), an inserted one and a reordering. Signed checkpoints go
further: someone who can write to the database can rewrite a whole chain, not forge the Ed25519 signature of a
checkpoint without the signing key.

The principles, the threat model and the canonical form of an entry are described in
[Integrity](https://damienharper.github.io/auditor-docs/auditor/concepts/integrity) (core documentation); how they
map to GDPR, ISO 27001, PCI DSS or NIS2 requirements in
[Compliance](https://damienharper.github.io/auditor-docs/auditor/compliance); which tables to chain, and why a
chained table cannot be in a dedicated database, in
[When to use it](https://damienharper.github.io/auditor-docs/auditor/concepts/integrity#-when-to-use-it). This page
covers the Eloquent provider;
with Laravel, [auditor-laravel](https://damienharper.github.io/auditor-docs/auditor-laravel/) configures it and adds
the `audit:verify`, `audit:checkpoint` and `audit:integrity:keygen` Artisan commands.

## 🔗 Enabling it

```php
use DH\Auditor\Provider\Eloquent\Configuration;

$configuration = new Configuration([
    'integrity' => true,                        // every audited model
    'integrity_signing_key' => $_ENV['AUDIT_SIGNING_KEY'] ?? null,
    'integrity_verify_keys' => [],              // public keys of former signing keys
]);
```

A model can also choose for itself, whatever the provider option (chaining only the models whose history
is evidence is usually the better choice, see [When to use it](https://damienharper.github.io/auditor-docs/auditor/concepts/integrity#-when-to-use-it)):

```php
#[Auditable(integrity: true)]
class Payment extends Model {}

// or in the model configuration, which takes precedence over the attribute (null keeps it)
'entities' => [
    App\Models\Payment::class => ['integrity' => true],
    App\Models\Session::class => ['integrity' => false],
],
```

A key pair is generated with `DH\Auditor\Integrity\KeyPair::generate()` (`ext-sodium`): keep its `secretKey` in a
secret of the application, give its `publicKey` to whoever verifies the audit tables (without the signing key, they
verify without recording: only the signing key records a verification).

Then update the schema (`SchemaManager::updateAuditSchema()`): the audit table of each chained model gets two columns,
`hash` and `previous_hash` (`CHAR(64)`), and three tables are created next to the audit tables:

| Table                          | Content |
|--------------------------------|---------|
| `{table_prefix}audit_chain`      | The head of each chained audit table: the hash of its last entry, and the last old entry of an [adoption](#-adopting-existing-entries) in progress |
| `{table_prefix}audit_checkpoint` | The checkpoints: seals, prunes and redactions |
| `{table_prefix}audit_verification` | The [verification records](#-verification-records): the result of each verification |

Models sharing an audit table must have the same `integrity` value: the provider refuses a configuration where they
differ. A chained table stays chained: with the option turned off, its new entries would be written without hash and
reported as unchained entries (`unchained_entry`), so `updateAuditSchema()` (and `audit:schema:update` in
auditor-laravel) refuses the change. To stop chaining a table, seal it and keep a copy of its checkpoints and
verification records, then drop its `hash` and `previous_hash` columns, its row of `{table_prefix}audit_chain` and its
rows of `{table_prefix}audit_verification` (a record of the former chain would tell a new one verified).

Integrity needs MySQL, MariaDB, PostgreSQL or SQLite: on another database, the schema update and the first chained
write are refused.

Entries written before the table was chained are left as they are: the verification counts them apart, as a notice.

## ⚙️ How it works

The entries are chained when they are written, in the transaction of the changes:

1. Before writing its first entry, the transaction locks the heads of the chained tables it writes to
   (`SELECT … FOR UPDATE`, one statement for all of them, in the byte order of their names, so that two transactions
   never wait for each other; `audit_table` has a binary collation on MySQL and MariaDB). Until a process has found the head
   of a table existing, it also creates it when missing (a statement that leaves an existing head as it is).
2. Each entry gets the hash of its canonical form linked to the previous hash (SHA-256), whether it is written alone
   or with a multi-row `INSERT` (`batch_size`). An entry written alone moves the head once its `INSERT` succeeded.
3. The heads are moved (one `UPDATE` statement, executed once per table), then the transaction commits: entries and
   heads together, or neither.

A change made outside of a transaction (auto-commit mode) is already committed when its entry is written: the entry
and the heads are then written in a transaction of their own. Inside a test transaction (`RefreshDatabase`), the
entries are written in it, as without integrity.

SQLite has no `FOR UPDATE`: there, the heads are first written unchanged (one more statement), which takes the write
lock of the database before they are read, so that concurrent writers wait for each other instead of failing. A
transaction that reads the database before its first write can still fail with "database is locked" when another one
writes meanwhile: that is SQLite's own rule, with or without integrity (`BEGIN IMMEDIATE` avoids it).

The cost is two statements per database transaction that writes chained entries (three on SQLite), whatever their number (in
auto-commit mode, each change also gets a transaction of its own), and the wait for the lock when concurrent transactions write to
the same table: they write their entries one after the other.

### Isolation level

- **MySQL**: any isolation level.
- **PostgreSQL**: `READ COMMITTED` (the default). In `REPEATABLE READ` or `SERIALIZABLE`, a transaction that locks a
  head moved by a concurrent one fails with a serialization error.
- **MariaDB 11.6 and later**: `READ COMMITTED`, or `innodb_snapshot_isolation=OFF`. In `REPEATABLE READ`, MariaDB
  refuses ("Record has changed since last read") the lock of a head moved since the first read of the transaction.
  Set the isolation level of the connection, for example with the `isolation_level` option of a Laravel `mysql` /
  `mariadb` connection, or `SET SESSION TRANSACTION ISOLATION LEVEL READ COMMITTED`.
- **SQLite**: no row lock; a transaction that has written holds the database lock until it commits, which serializes
  the writers the same way.

The audit table must be stored on the connection of the model it audits (the default): with a [storage
mapper](multi-database.md) that stores it elsewhere, its entries would be written outside of the audited transaction,
and the provider refuses to chain them, also while that connection has a transaction of its own open. An entry
dispatched by hand is linked in a transaction of its storage connection, also while another connection commits. The
audit table of a model is created on every storage, but chained only on the one that stores the model. Several
storages, each on the connection it audits, each keep the chain heads and the checkpoints of their own tables; two of
them cannot have a chained audit table of the same name: the schema update refuses it, and so does each integrity
command for that table (the others are still served). Rename the table of one of the two models before turning
integrity on. Two connections count as two storages, even to one database.

### Cost

Measured with `benchmarks/AuditBench.php` (`BENCH_N=50`, `batch_size: 'auto'`, `BENCH_INTEGRITY=1` for "on"),
interleaved runs, three rounds of ten iterations, median in milliseconds. PHP 8.4 CLI, Xdebug off; MySQL 8.4,
MariaDB 11.8 and PostgreSQL 17 in Docker on `127.0.0.1`, SQLite in memory.

| 50 models | SQLite off → on | MySQL off → on | MariaDB off → on | PostgreSQL off → on |
|---|---:|---:|---:|---:|
| created one by one, auto-commit mode | 5.25 → 8.66 | 62.7 → 102.7 | 24.8 → 53.2 | 31.0 → 62.5 |
| created in a transaction | 3.87 → 4.56 | 14.9 → 17.1 | 11.8 → 14.1 | 14.8 → 17.0 |
| updated in a transaction | 5.13 → 5.85 | 17.9 → 20.2 | 14.8 → 14.3 | 16.9 → 18.9 |
| deleted in a transaction | 2.53 → 2.99 | 13.7 → 15.3 | 10.9 → 12.1 | 15.0 → 15.5 |
| attached in a transaction | 7.34 → 8.07 | 21.9 → 25.3 | 18.1 → 17.6 | 19.2 → 20.1 |

- **Per transaction**: about 0.6 to 0.8 ms on a database server, 0.07 to 0.1 ms on SQLite; in auto-commit mode, each
  change pays it, with the transaction of its entry. On SQLite, the heads written unchanged before they are read
  (added after these runs) cost about 20 µs more: +10 % on the auto-commit scenario, within the dispersion of the
  measurements on the others (integrity on, final code against the measured one, interleaved runs).
- **Per entry**: 10 to 30 µs (the hash and the two columns), within the dispersion of the measurements for some
  scenarios on the servers.
- With integrity off, the code costs the same as before: the checks it adds take 0.1 µs per entry.

## ✍️ Signed checkpoints

A checkpoint is a statement on a chain, signed with an Ed25519 key and linked to the previous checkpoint of the table:

| Kind        | Written by                            | States |
|-------------|---------------------------------------|--------|
| `seal`      | `IntegrityManager::seal()`            | The last entry of the table, its id and hash |
| `prune`     | `RetentionPruner` (retention)         | Where the chain starts after its first entries were deleted |
| `redaction` | `IntegrityManager::recordRedaction()` | The hash an entry had before it was redacted |

Each checkpoint stores the algorithm of its signature (`algorithm`, covered by the signature, `ed25519` for now), so
that a post-quantum or hybrid signature can be added without changing the table: the `signature` column is a `TEXT`.
A checkpoint signed with an algorithm the installed version does not know is reported as `unsupported_algorithm` (a
newer version wrote it, or it was tampered with). See
[Keys](https://damienharper.github.io/auditor-docs/auditor/concepts/integrity#-keys).

```php
use DH\Auditor\Provider\Eloquent\Persistence\Integrity\IntegrityManager;

$manager = new IntegrityManager($provider);
foreach (array_keys($manager->getChainedTables()) as $auditTable) {
    $manager->seal($auditTable);    // null when the last entry is already sealed
}
```

Seal the tables on a schedule, every few minutes. To replace the signing key, keep the public key of the former one in
`integrity_verify_keys`: the checkpoints it signed stay valid.

Entries can only be removed or rewritten without a trace after the last seal, by someone who can also rewrite the head
of the table. A `CheckpointCreatedEvent` is dispatched (on the auditor's event dispatcher) after each checkpoint is
committed: publish the checkpoint outside of the database (object storage with a retention lock, a timestamping
authority…) and a rewrite of the checkpoints themselves is found too. A listener that fails does not undo the
checkpoint: `IntegrityManager` throws a `DH\Auditor\Exception\CheckpointDispatchException`, whose `$checkpoint` is the
stored checkpoint, to publish again. A prune deletes its entries all the same (the `RetentionPruner` prunes the root
index too): the statements run are in `$statements`.

## ⏰ Timestamps

A timestamp authority outside the application can prove that each checkpoint existed at a date: the proof no longer
depends on the clock or the key of the application. `Rfc3161TimestampAuthority` (core) asks an RFC 3161 authority
over HTTP through any PSR-18 client (Guzzle, Symfony HttpClient…); with a qualified authority (eIDAS), the date has a
legal presumption of accuracy.

```php
use DH\Auditor\Integrity\Timestamp\Rfc3161TimestampAuthority;
use GuzzleHttp\Client;
use GuzzleHttp\Psr7\HttpFactory;

$factory = new HttpFactory();
$configuration = new Configuration([
    'integrity' => true,
    'integrity_signing_key' => $_ENV['AUDIT_SIGNING_KEY'],
    'integrity_timestamp_authorities' => [new Rfc3161TimestampAuthority('https://freetsa.org/tsr', new Client(), $factory, $factory)],
    'integrity_timestamp_trusted_certificates' => [__DIR__.'/config/tsa/freetsa-cacert.pem'],
]);
```

`IntegrityManager::timestamp()` timestamps each checkpoint of a table once per authority, the earlier checkpoints that
have no timestamp of that authority included (a `prune` checkpoint, or one the authority missed while it was down).
Call it after `seal()`, outside any transaction: it returns the checkpoints timestamped and the failures (a
`TimestampException` per authority that failed, whose checkpoints are left for the next call). Only the checkpoints
that verify are timestamped: each must follow the checkpoint before it and carry a valid signature (checked with the
verify keys and the signing key); the others are failures too, until `verify()` explains them. A checkpoint changed
while it was timestamped keeps its timestamps as they were.

```php
$manager->seal('posts_audit');
[$timestamped, $failures] = $manager->timestamp('posts_audit');
```

The tokens are stored in the `timestamps` column of the checkpoint (a JSON list of `{type, authority, token}`), outside
its signed payload. The verification checks each token (CMS signature, certificate chain up to
`integrity_timestamp_trusted_certificates`, time-stamping usage, message imprint) and gives the date of the latest
(`IntegrityReport::$lastTimestamp`); without trusted certificate, or for a kind of timestamp it does not know, it
reports the `unverified_timestamps` notice. Once the certificate of an authority has expired, its tokens are reported
as `untrusted_timestamp`, unless another authority timestamped the checkpoint (the `superseded_timestamps` notice
then): timestamp with a second authority to keep the checkpoints provable. The checkpoints written after the first
timestamped one that have no timestamp are the `untimestamped_checkpoints` notice (an authority that failed, or
checkpoints signed again), those timestamped more than a day after their date the `late_timestamps` notice (the
same causes; `timestamped_afterwards` before the first checkpoint timestamped on time: an authority configured on a
table already sealed), and those dated after their timestamp or before the checkpoint they follow the `misdated_checkpoints`
notice (a wrong clock, or checkpoints signed again with another date). See
[Timestamps](https://damienharper.github.io/auditor-docs/auditor/concepts/integrity#-timestamps).

## 📌 Anchored copy

A copy of the checkpoints kept outside the database finds what the database alone cannot: the last checkpoints
deleted, then the entries after the last one left rewritten. `NdjsonCheckpointLog` (core) appends each checkpoint to
a file, one JSON object per line; put it on a write-once storage, or commit it to a Git repository. Create the file
once, empty (`touch /mnt/worm/checkpoints.ndjson`): a checkpoint is never appended to a file that does not exist, so
that a copy that was deleted fails the next publication instead of being started again:

```php
use DH\Auditor\Event\CheckpointCreatedEvent;
use DH\Auditor\Integrity\Anchor\NdjsonCheckpointLog;

$log = new NdjsonCheckpointLog('/mnt/worm/checkpoints.ndjson');
$auditor->getEventDispatcher()->addListener(CheckpointCreatedEvent::class, static fn (CheckpointCreatedEvent $event) => $log->publish($event->checkpoint));

$report = $manager->verify('posts_audit', anchored: $log->read());
```

Every checkpoint of the copy must be in the database, unchanged (`anchor_mismatch` otherwise); the checkpoints of the
database missing from the copy are reported by the `unanchored_checkpoints` notice. Any other store (an S3 bucket with
Object Lock, a transparency log) implements `CheckpointPublisherInterface`. A checkpoint whose publication failed is
appended with `$log->publishMissing($manager->getCheckpoints('posts_audit'))` (the scheduled seals of auditor-laravel
do it), never to a copy that does not exist.

## 📥 Adopting existing entries

The entries written before a table was chained are left out of the chain (the `entries_before_activation` notice).
`IntegrityManager::adopt()` chains them, in id order, then links the entries chained since the activation after them:

```php
[$old, $linked] = $manager->adopt('posts_audit', dryRun: true);   // what would be chained
[$old, $linked] = $manager->adopt('posts_audit');
$manager->seal('posts_audit');
```

It freezes those entries as they are when it runs: a change made before proves nothing. Run it right after enabling
`integrity`, before the first checkpoint: it is refused once a table has one, whose hashes would change. The entries
chained since the activation are checked first, up to the head read at the start (a broken chain or a missing head
is refused, not laundered), and so is every old entry (one that cannot be hashed, such as invalid JSON in a text
column, is refused): nothing is written when a check fails.

The run then records the adoption in `{table_prefix}audit_chain` (the id of the last old entry), with the head locked.
Until it is finished, no checkpoint can be written (seals, prunes and redactions are refused, the dry run of a prune
too: they would name hashes that the adoption changes), and `verify()` reports the `adoption_in_progress` notice: the
old entries chained so far are verified as a chain from the genesis, those not chained yet are counted as written
before the activation, and the entries chained since the activation as a chain of their own, from the genesis. A
verification that finds a broken link, an unchained entry or a head mismatch while the head or the adoption changed
under it (an adoption that chained, linked or unchained entries as they were read) is run again from the start, three
times at most (`IntegrityManager::VERIFY_ATTEMPTS`). The old entries are chained by batches (1,000 by default), one
transaction each, while the application keeps writing (on SQLite, each batch takes the write lock before it reads, so
that it is not refused once another connection wrote). The entries chained since the activation are then linked again
with the head of the table locked, each checked again: the writes to the table wait meanwhile, for as long as it takes to
rewrite the entries written since the activation (adopt right after enabling integrity, while they are few: a long wait
can exceed the lock wait timeout of the database, `innodb_lock_wait_timeout` or `lock_timeout`). The head is moved and the adoption cleared in the same
transaction. An interrupted run goes on where it stopped when it runs again, with the old entries recorded by the first
run (the entries written since are not old ones), once it has checked the old entries that run chained: changed
meanwhile, they are refused. When it cannot finish (the chain was changed meanwhile, the database
refuses a write), `abandonAdoption()` gives the old entries it chained back their state before the adoption, from the
last one down, by batches (`abandonAdoption('posts_audit', 500)`, 1,000 by default) with the head locked for each batch
only, then clears it (`$manager->hasAdoptionInProgress('posts_audit')` tells whether one is in progress). The old
entries left chained stay a chain from the genesis, which a verification accepts: an interrupted abandon goes on when it
runs again. Each batch checks, at its end, that the adoption is still in progress and that the entry before it still
has the hash the batch follows, and the link checks both again with the head locked: a run abandoned by another process
meanwhile stops, its last batch rolled back (or the database stops one of the two, as a deadlock: abandon a run that
stopped, not one that runs). Of two runs started together, the second is refused once the first has recorded its
adoption, or finished it. It updates the `hash` and
`previous_hash` columns and the `{table_prefix}audit_chain` table: run it with a user allowed to.

The legacy columns (`transaction_hash`, `blame_user`, `blame_user_fqdn`, `blame_user_firewall`, `ip`), which
`Entry::fromArray()` reads whenever a row has them, are part of the hash of an entry once they hold a value: a column
of them added to a chained table cannot give an entry an author or an IP unnoticed. On a table
[upgraded in place](schema.md#upgrading-a-legacy-audit-table), drop them before adopting its entries, or keep them:
dropping them afterwards changes the hashes of the entries that had a value in them.

## ✅ Verifying

```php
$report = $manager->verify('posts_audit');              // from the start
$report = $manager->verify('posts_audit', true);        // the entries written since the last seal
$report = $manager->verify('posts_audit', anchored: $log->read());   // compared with an anchored copy

if (!$report->isValid()) {
    // $report->getViolations(): kind, message, entry id, checkpoint id
}
```

The verification reads the entries by pages of 1,000, in id order, and keeps none in memory. It runs while entries
are written: the head is read first, and the entries written meanwhile continue the chain after it.

## 🗂️ Verification records

`IntegrityManager::recordVerification($report, $anchored)` stores the result of a verification in
`{table_prefix}audit_verification` (see
[Verification records](https://damienharper.github.io/auditor-docs/auditor/concepts/integrity#-verification-records)): when it started, whether it was valid, the findings by
kind, signed with the signing key when it is configured. `getLastVerification($auditTable)` reads the one that tells the state of
the table: the latest by the start of its verification, or, when that one is a verification from the last seal that
passed, the last failure before it that no verification of the whole table cleared. With a
key (the signing key, or verify keys), only the signed records are read, so a host that has the verify keys but not the
signing key cannot record a verification (`LogicException`): run the verifications where the signing key is. A record
that cannot be read is skipped.
`audit:verify` of auditor-laravel records each verification this way, unless given `--no-record`.

```php
$report = $manager->verify('posts_audit');
$record = $manager->recordVerification($report);
```

The `Reader` implements `IntegrityStatusReaderInterface` (see
[Integrity status](https://damienharper.github.io/auditor-docs/auditor/querying#integrity-status-integritystatusreaderinterface)): the state of each chained
table, read from these records and the checkpoints, without verifying it, with the roles of the models. Four queries
per table: the last record, the last seal (ignored when its signature does not verify), the entries written since
(counted up to 10,001), the adoption in progress; plus a savepoint on PostgreSQL in a transaction, one more query by
500 records when the last ones cannot be read, and one when the last record is a verification from the last seal that
passed: it reads back the failures and the verifications of the whole table, as a failure stays until one of the whole
table passes. A status is the one of the whole table: neither the `read_scope` nor the roles of the entities that share
it narrow it. A run that found the anchored copy unavailable (`anchor_unavailable`) is a failure like the others: once
the copy is back, run a verification of the whole table. A table whose status cannot be read (a failed query) is left out of `getIntegrityStatuses()`.

```php
use DH\Auditor\Integrity\IntegrityState;

foreach ($reader->getIntegrityStatuses() as $model => $status) {
    if (IntegrityState::Verified !== $status->state()) {
        // failed, never verified, or a record whose signature does not verify
    }
}
```

The records are not purged with the entries: one row per table and verification, a few hundred bytes. Delete the old
ones by hand when they pile up (`DELETE FROM {table_prefix}audit_verification WHERE verified_at < …`), keeping, for
each table, the last signed record and the last verification of the whole table (`first_entry_id` in `data`) that
could read it: a verification from the last seal takes the start of the chain from it.

## 🧹 Retention

`RetentionPruner` (the retention policies `max_age` and `max_entries`) deletes only the start of a chained table, up
to the first entry it keeps, so that the chain stays whole: an entry it selects after one it keeps stays until the next
run that can reach it. A `prune` checkpoint records the deletion (number of entries, condition), signed when a signing
key is configured.

## 🙈 Erasure (GDPR)

Personal data in an audit entry can be erased (or anonymized) without breaking the chain: change the entry, then record
the redaction.

```php
$connection->table('authors_audit')->where('id', $id)->update(['blame' => null, 'blame_id' => null]);

new IntegrityManager($provider)->recordRedaction('authors_audit', $id);
```

The checkpoint keeps the hash the entry had and the hash of its content now: the verification counts the entry as
redacted instead of modified. The chain is not rewritten: the following entries keep their hashes.

## 🔍 What is detected

| Change                                                          | Found by |
|-----------------------------------------------------------------|----------|
| An entry modified                                               | Its hash (`modified_entry`) |
| An entry deleted, inserted or moved                             | The link of the next entry (`broken_link`) |
| The last entries deleted                                        | The head (`head_mismatch`) |
| The last entries deleted and the head rewritten                 | A seal of a deleted entry (`checkpoint_mismatch`) |
| A whole chain rewritten, head included                          | A seal (`checkpoint_mismatch`) |
| A checkpoint modified, deleted or forged                        | The checkpoint chain and the signatures |
| The last checkpoints deleted, the entries after the last one left rewritten | The [anchored copy](#-anchored-copy) (`anchor_mismatch`) |
| Everything rewritten, checkpoints included, with the signing key | The anchored copy, and the [timestamps](#-timestamps) of the checkpoints |

## Next Steps

- [Configuration](configuration.md)
- [Audit tables](schema.md)
- [Integrity in production](https://damienharper.github.io/auditor-docs/auditor/guides/integrity-in-production): the rollout, step by step, and the [Integrity FAQ](https://damienharper.github.io/auditor-docs/auditor/guides/integrity-faq)
