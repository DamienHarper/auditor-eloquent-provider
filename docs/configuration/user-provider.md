# User Provider Configuration

> **Identify who made changes to audited models**

The user provider is responsible for identifying who made changes to audited Eloquent models.

## 🔍 Overview

When an audit entry is created, auditor can record:

- **blame_id** - The unique identifier of the user
- **blame_user** - The username or display name

This information comes from the user provider callback.

## 🚀 Setting Up a User Provider

### Basic Example

```php
<?php

use DH\Auditor\Configuration;
use DH\Auditor\User\User;

$configuration = new Configuration(['enabled' => true]);

$configuration->setUserProvider(function (): ?User {
    $currentUser = $this->getAuthenticatedUser();

    if (null === $currentUser) {
        return null;  // No user authenticated
    }

    return new User(
        (string) $currentUser->getId(),    // User ID (stored as blame_id)
        $currentUser->getUsername()         // Username (stored as blame_user)
    );
});
```

### Laravel Integration

```php
<?php

use DH\Auditor\User\User;
use Illuminate\Support\Facades\Auth;

$configuration->setUserProvider(function (): ?User {
    $user = Auth::user();

    if (null === $user) {
        return null;
    }

    return new User(
        (string) $user->getAuthIdentifier(),
        $user->name ?? $user->email
    );
});
```

## 📦 The User Class

The built-in `User` class is a simple value object:

```php
<?php

namespace DH\Auditor\User;

class User implements UserInterface
{
    public function __construct(
        private ?string $identifier,
        private ?string $username
    ) {}

    public function getIdentifier(): ?string
    {
        return $this->identifier;
    }

    public function getUsername(): ?string
    {
        return $this->username;
    }
}
```

## 🧩 Custom User Implementation

You can create your own user class by implementing `UserInterface`:

```php
<?php

namespace App\Audit;

use DH\Auditor\User\UserInterface;

class AppUser implements UserInterface
{
    public function __construct(
        private string $id,
        private string $username,
        private string $email
    ) {}

    public function getIdentifier(): ?string
    {
        return $this->id;
    }

    public function getUsername(): ?string
    {
        return sprintf('%s <%s>', $this->username, $this->email);
    }
}
```

## 🌐 CLI / Queue Context

> [!TIP]
> For CLI commands or queued jobs, consider providing meaningful context so audit entries remain useful.

```php
<?php

$configuration->setUserProvider(function (): ?User {
    if (PHP_SAPI === 'cli') {
        return new User('CLI', 'System (CLI)');
    }

    // Check for API token header
    $token = $_SERVER['HTTP_X_API_TOKEN'] ?? null;
    if ($token) {
        $apiUser = $this->apiUserRepository->findByToken($token);
        if ($apiUser) {
            return new User((string) $apiUser->getId(), 'API: '.$apiUser->getName());
        }
    }

    // Regular authenticated user
    $user = $this->getAuthenticatedUser();
    if ($user) {
        return new User((string) $user->getId(), $user->getUsername());
    }

    return null;
});
```

## 🔍 Accessing User Info from Audit Entries

When reading audit entries, you can access the recorded user information:

```php
<?php

$reader = new Reader($provider);
$audits = $reader->createQuery(Post::class, ['object_id' => 42])->execute();

foreach ($audits as $entry) {
    echo 'User ID:   ' . $entry->getUserId();     // blame_id
    echo 'Username:  ' . $entry->getUsername();   // blame_user
    echo 'User FQDN: ' . $entry->getUserFqdn();  // blame_user_fqdn
}
```

## ✅ Best Practices

1. **Always return `null` when no user is available** - Don't create fake users
2. **Use meaningful identifiers** - Use the actual user ID, not just the username
3. **Handle all contexts** - Web, CLI, queued jobs, API tokens
4. **Include useful context in the username** - Consider including the user's email or role

> [!IMPORTANT]
> Always return `null` when there's no authenticated user. Don't create placeholder users as this leads to confusing audit trails.

---

## Related

- 🔐 [Security Provider Configuration](security-provider.md)
- 🛡️ [Role Checker Configuration](role-checker.md)
