# Attributes Reference

> **Configure model auditing with PHP 8 attributes**

Auditor uses PHP 8 attributes to configure Eloquent model auditing. These attributes are defined in the `damienharper/auditor` core library and are shared across all providers.

## 📋 Overview

| Attribute       | Target   | Description                               |
|-----------------|----------|-------------------------------------------|
| `#[Auditable]`  | Class    | Marks a model for auditing                |
| `#[Ignore]`     | Property | Excludes a property from auditing         |
| `#[Security]`   | Class    | Defines who can view model audits         |

## 📝 #[Auditable]

Marks an Eloquent model as auditable.

### Namespace

```php
use DH\Auditor\Attribute\Auditable;
```

### Usage

```php
<?php

use DH\Auditor\Attribute\Auditable;
use Illuminate\Database\Eloquent\Model;

#[Auditable]
class Post extends Model
{
    // Model will be audited
}
```

### Parameters

| Parameter  | Type   | Default | Description                        |
|------------|--------|---------|------------------------------------|
| `enabled`  | `bool` | `true`  | Whether auditing is enabled        |

### Examples

```php
// Auditing enabled (default)
#[Auditable]
class Post extends Model {}

// Explicitly enabled
#[Auditable(enabled: true)]
class Post extends Model {}

// Disabled by default (can be enabled at runtime)
#[Auditable(enabled: false)]
class DraftPost extends Model {}
```

### Enabling/Disabling at Runtime

```php
$configuration = $provider->getConfiguration();

$configuration->disableAuditFor(Post::class);
$configuration->enableAuditFor(Post::class);
```

## 🚫 #[Ignore]

Excludes a property from being tracked in audits.

### Namespace

```php
use DH\Auditor\Attribute\Ignore;
```

### Usage

```php
<?php

use DH\Auditor\Attribute\Auditable;
use DH\Auditor\Attribute\Ignore;
use Illuminate\Database\Eloquent\Model;

#[Auditable]
class User extends Model
{
    protected $fillable = ['name', 'email', 'password'];

    #[Ignore]  // Password changes won't be logged
    protected string $password = '';

    #[Ignore]  // Tokens shouldn't be in audit logs
    protected ?string $remember_token = null;
}
```

### Parameters

The `#[Ignore]` attribute has no parameters.

### Common Use Cases

```php
#[Auditable]
class User extends Model
{
    // Security-sensitive fields
    #[Ignore]
    protected string $password = '';

    #[Ignore]
    protected ?string $remember_token = null;

    #[Ignore]
    protected ?string $two_factor_secret = null;

    // Frequently changing but low-value fields
    #[Ignore]
    protected ?int $login_count = null;

    #[Ignore]
    protected ?\DateTimeInterface $last_activity_at = null;
}
```

### Inheritance

The `#[Ignore]` attribute is inherited through the class hierarchy:

```php
#[Auditable]
class BaseModel extends Model
{
    #[Ignore]
    protected ?string $internal_cache = null;
}

class Post extends BaseModel
{
    // internal_cache is also ignored here
}
```

## 🔐 #[Security]

Defines which roles are allowed to view audits for a model.

### Namespace

```php
use DH\Auditor\Attribute\Security;
```

### Usage

```php
<?php

use DH\Auditor\Attribute\Auditable;
use DH\Auditor\Attribute\Security;
use Illuminate\Database\Eloquent\Model;

#[Auditable]
#[Security(view: ['ROLE_ADMIN'])]
class User extends Model
{
    // Only users with ROLE_ADMIN can view User audits
}
```

### Parameters

| Parameter | Type            | Required | Description                              |
|-----------|-----------------|----------|------------------------------------------|
| `view`    | `array<string>` | Yes      | Array of roles allowed to view audits    |

### Examples

```php
// Single role
#[Security(view: ['ROLE_ADMIN'])]
class User extends Model {}

// Multiple roles (any of them grants access)
#[Security(view: ['ROLE_ADMIN', 'ROLE_AUDITOR', 'ROLE_COMPLIANCE'])]
class Order extends Model {}
```

### How It Works

The role checker callback is invoked when the `Reader` creates a query:

1. `Reader::createQuery()` is called for a model
2. The role checker receives the model class and `'view'` scope
3. If the role checker returns `false`, an `AccessDeniedException` is thrown

```php
$configuration->setRoleChecker(function (string $entity, string $scope) use ($provider): bool {
    $entities = $provider->getConfiguration()->getEntities();

    if (!isset($entities[$entity]['roles'][$scope])) {
        return true;
    }

    foreach ($entities[$entity]['roles'][$scope] as $role) {
        if ($this->currentUserHasRole($role)) {
            return true;
        }
    }

    return false;
});
```

## 📄 Complete Example

```php
<?php

namespace App\Model;

use DH\Auditor\Attribute\Auditable;
use DH\Auditor\Attribute\Ignore;
use DH\Auditor\Attribute\Security;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Auditable]
#[Security(view: ['ROLE_ADMIN', 'ROLE_USER_AUDITOR'])]
class User extends Model
{
    protected $table = 'users';

    protected $fillable = [
        'name',
        'email',
        'roles',
    ];

    #[Ignore]  // Don't audit password changes (security)
    protected string $password = '';

    #[Ignore]  // Don't audit tokens
    protected ?string $remember_token = null;

    #[Ignore]  // Don't audit two-factor secrets
    protected ?string $two_factor_secret = null;

    #[Ignore]  // Frequent updates, low audit value
    protected ?\DateTimeInterface $last_login_at = null;

    public function posts(): HasMany
    {
        return $this->hasMany(Post::class);
    }
}
```

## 🔀 Combining with Programmatic Configuration

> [!TIP]
> Attributes can be combined with or overridden by programmatic configuration.

```php
use DH\Auditor\Provider\Eloquent\Configuration;

$configuration = new Configuration([
    'entities' => [
        // Override the Security attribute — more restrictive
        User::class => [
            'roles' => ['view' => ['ROLE_SUPER_ADMIN']],
        ],

        // Add additional ignored columns on top of attribute-defined ones
        Post::class => [
            'ignored_columns' => ['view_count'],
        ],

        // Completely disable auditing despite #[Auditable]
        DraftPost::class => [
            'enabled' => false,
        ],
    ],
]);
```

## ✅ Best Practices

1. **Always ignore sensitive data** - Passwords, tokens, secrets, two-factor keys
2. **Use `#[Security]` for sensitive models** - Users, payments, orders, etc.
3. **Consider ignoring high-frequency low-value columns** - `last_activity_at`, counters
4. **Apply the principle of least privilege** - Start restrictive, relax as needed

> [!WARNING]
> Never audit password fields or authentication tokens. Always use `#[Ignore]` on all security-sensitive properties.

---

## Next Steps

- ⚙️ [Configuration Reference](configuration.md)
- 🔍 [Querying Audits](../../querying/index.md)
- 🛡️ [Role Checker Configuration](../../configuration/role-checker.md)
