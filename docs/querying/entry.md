# Entry Reference

> **The audit log entry model**

An `Entry` object represents a single audit log record. It is returned by `Query::execute()` and is part of the `damienharper/auditor` core library.

## 📦 The Entry Class

```php
use DH\Auditor\Model\Entry;
```

`Entry` is a read-only value object hydrated from a database row.

## 📋 Available Methods

| Method                 | Return Type            | Description                                              |
|------------------------|------------------------|----------------------------------------------------------|
| `getId()`              | `int`                  | Auto-increment primary key of the audit entry            |
| `getType()`            | `string`               | Action type: `insert`, `update`, `remove`, `associate`, `dissociate` |
| `getObjectId()`        | `string`               | Primary key of the audited model                         |
| `getDiscriminator()`   | `string\|null`         | Reserved for future use (model class discriminator)      |
| `getTransactionHash()` | `string\|null`         | Hash grouping changes from the same event batch          |
| `getDiffs()`           | `string\|null`         | Raw JSON string of the changes                           |
| `getExtraData()`       | `string\|null`         | Raw JSON string of custom extra data                     |
| `getUserId()`          | `string\|null`         | Identifier of the user who made the change (`blame_id`)  |
| `getUsername()`        | `string\|null`         | Display name of the user (`blame_user`)                  |
| `getUserFqdn()`        | `string\|null`         | Class name of the user object (`blame_user_fqdn`)        |
| `getUserFirewall()`    | `string\|null`         | Context/firewall name (`blame_user_firewall`)            |
| `getIp()`              | `string\|null`         | Client IP address                                        |
| `getCreatedAt()`       | `\DateTimeImmutable`   | Timestamp of when the audit entry was created            |

## 🔍 Reading Diffs

The `getDiffs()` method returns a raw JSON string. Decode it to work with the change data:

```php
<?php

$audits = $reader->createQuery(Post::class, ['object_id' => 42])->execute();

foreach ($audits as $entry) {
    $diffs = json_decode($entry->getDiffs(), true);

    if ('insert' === $entry->getType()) {
        // Insert diffs: field => ['new' => value]
        foreach ($diffs as $field => $change) {
            if ('@source' === $field) continue;
            echo "  Set $field to: " . $change['new'] . "\n";
        }
    }

    if ('update' === $entry->getType()) {
        // Update diffs: field => ['old' => value, 'new' => value]
        foreach ($diffs as $field => $change) {
            $old = $change['old'] ?? '(null)';
            $new = $change['new'] ?? '(null)';
            echo "  $field: $old → $new\n";
        }
    }

    if ('remove' === $entry->getType()) {
        // Remove diffs: summary of the deleted model
        echo "  Deleted: " . $diffs['label'] . " (id=" . $diffs['id'] . ")\n";
    }
}
```

### Diff Structure by Action Type

**`insert`**
```json
{
  "@source": { "id": 42, "class": "App\\Model\\Post", "label": "Hello World", "table": "posts" },
  "title":   { "new": "Hello World" },
  "content": { "new": "My first post." }
}
```

**`update`**
```json
{
  "title": { "old": "Hello World", "new": "Hello auditor!" }
}
```

**`remove`**
```json
{
  "id":    42,
  "class": "App\\Model\\Post",
  "label": "Hello auditor!",
  "table": "posts"
}
```

**`associate` / `dissociate`**
```json
{
  "source": { "id": 1, "class": "App\\Model\\Post", "label": "Post #1", "table": "posts", "field": "tags" },
  "target": { "id": 5, "class": "App\\Model\\Tag", "table": "post_tag" }
}
```

## 💡 Reading Extra Data

```php
$extra = json_decode($entry->getExtraData(), true);

if (null !== $extra) {
    echo 'Reason: ' . ($extra['reason'] ?? 'unknown') . "\n";
}
```

## 📅 Timezone Handling

The `created_at` timestamp is returned as a `\DateTimeImmutable` object. Its timezone is set to the timezone configured in the auditor `Configuration`:

```php
$configuration = new Configuration(['timezone' => 'Europe/Paris']);

// ...

foreach ($entries as $entry) {
    $dt = $entry->getCreatedAt();
    echo $dt->format('Y-m-d H:i:s T'); // e.g., 2024-06-15 14:30:00 CEST
}
```

## 📝 Full Example

```php
<?php

use DH\Auditor\Provider\Eloquent\Persistence\Reader\Reader;

$reader = new Reader($provider);
$entries = $reader->createQuery(App\Model\Post::class, [
    'object_id' => 42,
    'page'      => 1,
    'page_size' => 10,
])->execute();

foreach ($entries as $entry) {
    printf(
        "[%s] %s #%s — by %s (%s) from %s at %s\n",
        $entry->getType(),
        'App\Model\Post',
        $entry->getObjectId(),
        $entry->getUsername() ?? 'anonymous',
        $entry->getUserId() ?? '-',
        $entry->getIp() ?? '-',
        $entry->getCreatedAt()->format('Y-m-d H:i:s')
    );

    $diffs = json_decode($entry->getDiffs(), true) ?? [];
    foreach ($diffs as $field => $change) {
        if (str_starts_with($field, '@')) continue;
        $old = $change['old'] ?? null;
        $new = $change['new'] ?? null;
        printf("  %s: %s → %s\n", $field, $old ?? '(null)', $new ?? '(null)');
    }
}
```

---

## Related

- 🔍 [Querying Audits](index.md)
- 🔧 [Filters Reference](filters.md)
- 💡 [Extra Data](../extra-data.md)
