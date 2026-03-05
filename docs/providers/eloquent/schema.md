# Schema Management

> **Create and manage audit tables in your database**

This guide covers how to create and manage audit tables using the `SchemaManager`.

## 🔍 Overview

For each audited model, the provider creates a corresponding audit table to store the change history. The `SchemaManager` class handles all schema operations using the Illuminate Schema Builder.

## 🏗️ Audit Table Structure

Each audit table has the following structure:

```sql
CREATE TABLE posts_audit (
    id                  BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    type                VARCHAR(10)   NOT NULL,
    object_id           VARCHAR(255)  NOT NULL,
    discriminator       VARCHAR(255)  NULL,
    transaction_hash    VARCHAR(40)   NULL,
    diffs               JSON          NULL,
    extra_data          JSON          NULL,
    blame_id            VARCHAR(255)  NULL,
    blame_user          VARCHAR(255)  NULL,
    blame_user_fqdn     VARCHAR(255)  NULL,
    blame_user_firewall VARCHAR(100)  NULL,
    ip                  VARCHAR(45)   NULL,
    created_at          DATETIME      NOT NULL,

    INDEX type_<hash>_idx           (type),
    INDEX object_id_<hash>_idx      (object_id),
    INDEX discriminator_<hash>_idx  (discriminator),
    INDEX transaction_hash_<hash>_idx (transaction_hash),
    INDEX blame_id_<hash>_idx       (blame_id),
    INDEX created_at_<hash>_idx     (created_at)
);
```

### Column Details

| Column                | Type          | Description                                                     |
|-----------------------|---------------|-----------------------------------------------------------------|
| `id`                  | BIGINT (PK)   | Auto-increment primary key                                      |
| `type`                | VARCHAR(10)   | Action: insert, update, remove, associate, dissociate           |
| `object_id`           | VARCHAR(255)  | The primary key of the audited model                            |
| `discriminator`       | VARCHAR(255)  | Reserved (model class, for future inheritance support)          |
| `transaction_hash`    | VARCHAR(40)   | Groups changes from the same event batch                        |
| `diffs`               | JSON          | JSON-encoded change data                                        |
| `extra_data`          | JSON          | Custom extra data (populated via `LifecycleEvent` listener)     |
| `blame_id`            | VARCHAR(255)  | User identifier who made the change                             |
| `blame_user`          | VARCHAR(255)  | Username/display name                                           |
| `blame_user_fqdn`     | VARCHAR(255)  | Full class name of the user object                              |
| `blame_user_firewall` | VARCHAR(100)  | Context/firewall name                                           |
| `ip`                  | VARCHAR(45)   | Client IP address (IPv4 or IPv6)                                |
| `created_at`          | DATETIME      | When the audit entry was created                                |

## 🛠️ Using SchemaManager

### Creating the Schema Manager

```php
<?php

use DH\Auditor\Provider\Eloquent\Persistence\Schema\SchemaManager;

$schemaManager = new SchemaManager($provider);
```

### Updating the Schema

Creates audit tables for models that don't have one yet, and adds missing columns to existing ones:

```php
// Create / update all audit tables
$schemaManager->updateAuditSchema();
```

> [!NOTE]
> `updateAuditSchema()` is safe to run repeatedly. It checks for existing tables and columns before making changes.

### Getting the Audit Table Name

```php
// Get the computed audit table name for a model class
$tableName = $schemaManager->getAuditTableName(App\Model\Post::class);
// e.g., "posts_audit"
```

## 📛 Table Naming

### Default Naming

By default, audit tables are named: `{model_table}_audit`

| Model Table | Audit Table       |
|-------------|-------------------|
| `users`     | `users_audit`     |
| `posts`     | `posts_audit`     |
| `blog_posts`| `blog_posts_audit`|

### Custom Prefix/Suffix

```php
use DH\Auditor\Provider\Eloquent\Configuration;

// Prefix only: audit_posts
$config = new Configuration([
    'table_prefix' => 'audit_',
    'table_suffix' => '',
]);

// Suffix only: posts_history
$config = new Configuration([
    'table_prefix' => '',
    'table_suffix' => '_history',
]);

// Both: audit_posts_log
$config = new Configuration([
    'table_prefix' => 'audit_',
    'table_suffix' => '_log',
]);
```

## 🔄 Schema Changes

### Adding a New Audited Model

When you add `#[Auditable]` to a new model and add it to the configuration:

1. Call `$schemaManager->updateAuditSchema()` to create the new audit table.

### Removing an Audited Model

> [!NOTE]
> When you remove a model from the auditing configuration, the audit table is **not** automatically deleted. Historical data is preserved. Drop the table manually if you no longer need it.

### Modifying Model Fields

> [!TIP]
> Adding or removing fields from a model requires **no schema changes** to the audit table. Diffs are stored as JSON, so new fields appear in future audits automatically and removed fields simply won't appear in new entries.

## 🗄️ Database-Specific Notes

### MySQL / MariaDB

- Native `JSON` column type is used for `diffs` and `extra_data`
- InnoDB engine is recommended for transactional integrity

### PostgreSQL

- Native `JSON` support
- Consider `JSONB` for better indexing performance — this would require a custom migration

### SQLite

> [!NOTE]
> SQLite supports JSON operations natively from version 3.38+. Older versions store JSON as TEXT. SQLite is recommended for development and testing only.

## ⚡ Performance Considerations

1. **Indexed columns** - All common query columns (`type`, `object_id`, `transaction_hash`, `blame_id`, `created_at`) are indexed at creation time
2. **JSON storage** - Use native JSON types (MySQL, PostgreSQL) for the best query performance on `diffs`
3. **Archiving** - Implement a periodic cleanup or archiving strategy for high-volume applications
4. **Separate database** - Consider storing audits in a dedicated database to avoid impacting your application's performance

---

## Next Steps

- 🔍 [Querying Audits](../../querying/index.md)
- 🗄️ [Multi-Database Setup](multi-database.md)
- 💡 [Extra Data](../../extra-data.md)
