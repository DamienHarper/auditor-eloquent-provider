# Querying Audits

> **Read and query audit entries with the Reader and Query APIs**

This guide covers how to read and query audit entries using the `Reader` and `Query` APIs.

## 🔍 Overview

The EloquentProvider includes a querying system built on top of the Illuminate Query Builder:

```mermaid
flowchart LR
    R["Reader"] --> Q["Query"]
    Q --> F["Filters"]
    Q --> E["Entry[]"]
```

- **Reader** - Factory for creating queries and utilities
- **Query** - Builds and executes audit queries
- **Filters** - Filter results by various criteria
- **Entry** - Represents a single audit log entry

## 📖 The Reader Class

### Creating a Reader

```php
<?php

use DH\Auditor\Provider\Eloquent\Persistence\Reader\Reader;

$reader = new Reader($provider);
```

### Creating a Query

```php
// Simple query for all audits of a model
$query = $reader->createQuery(App\Model\Post::class);
$audits = $query->execute();

// Query with options
$query = $reader->createQuery(App\Model\Post::class, [
    'object_id' => 42,        // Specific model ID
    'type'      => 'update',  // Action type
    'page'      => 1,         // Pagination
    'page_size' => 20,
]);
```

### Query Options

| Option             | Type                    | Default | Description                               |
|--------------------|-------------------------|---------|-------------------------------------------|
| `object_id`        | `int\|string\|array`    | `null`  | Filter by model ID(s)                     |
| `type`             | `string\|array`         | `null`  | Filter by action type(s)                  |
| `blame_id`         | `int\|string\|array`    | `null`  | Filter by user ID(s) who made changes     |
| `user_id`          | `int\|string\|array`    | `null`  | Alias for `blame_id`                      |
| `transaction_hash` | `string\|array`         | `null`  | Filter by transaction hash(es)            |
| `page`             | `int\|null`             | `1`     | Page number (1-based)                     |
| `page_size`        | `int\|null`             | `50`    | Number of entries per page                |

## 📄 Executing a Query

```php
// Returns an array of Entry objects
$entries = $query->execute();

// Returns the total count (ignoring pagination)
$total = $query->count();
```

## 📃 Pagination

```php
<?php

$query = $reader->createQuery(App\Model\Post::class);
$result = $reader->paginate($query, page: 2, pageSize: 25);

// $result contains:
// 'results'         → \ArrayIterator<Entry>
// 'currentPage'     → int
// 'hasPreviousPage' → bool
// 'hasNextPage'     → bool
// 'previousPage'    → int|null
// 'nextPage'        → int|null
// 'numPages'        → int
// 'haveToPaginate'  → bool
// 'numResults'      → int
// 'pageSize'        → int

foreach ($result['results'] as $entry) {
    echo $entry->getType() . ': ' . $entry->getDiffs();
}
```

## 🔎 Querying by Transaction Hash

Retrieve all audit entries related to the same "flush" batch across all configured models:

```php
<?php

// Get all entries that belong to the same transaction
$byEntity = $reader->getAuditsByTransactionHash('abc123def456...');

// Returns: ['App\Model\Post' => [Entry, ...], 'App\Model\Comment' => [Entry, ...]]
foreach ($byEntity as $entityClass => $entries) {
    echo "Model: $entityClass\n";
    foreach ($entries as $entry) {
        echo '  ' . $entry->getType() . ' #' . $entry->getObjectId() . "\n";
    }
}
```

> [!NOTE]
> `getAuditsByTransactionHash()` silently skips models for which the current user does not have the `view` role.

## 🔍 Filtering Examples

### Filter by Model ID

```php
// Single ID
$query = $reader->createQuery(Post::class, ['object_id' => 42]);

// Multiple IDs
$query = $reader->createQuery(Post::class, ['object_id' => [1, 2, 3]]);
```

### Filter by Action Type

```php
// Single type
$query = $reader->createQuery(Post::class, ['type' => 'update']);

// Multiple types
$query = $reader->createQuery(Post::class, ['type' => ['insert', 'update']]);
```

### Filter by User

```php
$query = $reader->createQuery(Post::class, ['blame_id' => 'user-123']);
```

### Filter by Transaction Hash

```php
$query = $reader->createQuery(Post::class, ['transaction_hash' => 'abc123...']);
```

### Advanced Filtering

For advanced filtering not covered by the `createQuery` options, you can add filters manually:

```php
<?php

use DH\Auditor\Provider\Eloquent\Persistence\Reader\Filter\DateRangeFilter;
use DH\Auditor\Provider\Eloquent\Persistence\Reader\Query;

$query = $reader->createQuery(Post::class);

// Filter by date range
$query->addFilter(new DateRangeFilter(
    Query::CREATED_AT,
    new \DateTimeImmutable('2024-01-01'),
    new \DateTimeImmutable('2024-12-31')
));

$entries = $query->execute();
```

See [Filters Reference](filters.md) for all available filters.

## 📦 Working with Entries

```php
foreach ($entries as $entry) {
    $entry->getId();              // int - audit entry ID
    $entry->getType();            // string - 'insert', 'update', 'remove', 'associate', 'dissociate'
    $entry->getObjectId();        // string - model primary key
    $entry->getTransactionHash(); // string
    $entry->getDiffs();           // string|null - raw JSON
    $entry->getExtraData();       // string|null - raw JSON
    $entry->getUserId();          // string|null - blame_id
    $entry->getUsername();        // string|null - blame_user
    $entry->getUserFqdn();        // string|null - blame_user_fqdn
    $entry->getUserFirewall();    // string|null - blame_user_firewall
    $entry->getIp();              // string|null
    $entry->getCreatedAt();       // \DateTimeImmutable
}
```

See [Entry Reference](entry.md) for a complete description.

## 🔐 Access Control

`Reader::createQuery()` automatically checks the role checker before returning the query:

```php
use DH\Auditor\Exception\AccessDeniedException;

try {
    $query = $reader->createQuery(App\Model\Payment::class);
} catch (AccessDeniedException $e) {
    // Current user does not have permission to view Payment audits
}
```

---

## Next Steps

- 🔧 [Filters Reference](filters.md)
- 📦 [Entry Reference](entry.md)
- 💡 [Extra Data](../extra-data.md)
