# auditor-eloquent-provider [![Tweet](https://img.shields.io/twitter/url/http/shields.io.svg?style=social)](https://twitter.com/intent/tweet?text=auditor-eloquent-provider,%20Eloquent%20ORM%20audit%20logs%20made%20easy.&url=https://github.com/DamienHarper/auditor-eloquent-provider&hashtags=auditor)

[![Latest Stable Version](https://poser.pugx.org/damienharper/auditor-eloquent-provider/v/stable)](https://packagist.org/packages/damienharper/auditor-eloquent-provider)
[![Latest Unstable Version](https://poser.pugx.org/damienharper/auditor-eloquent-provider/v/unstable)](https://packagist.org/packages/damienharper/auditor-eloquent-provider)
[![auditor-eloquent-provider CI](https://github.com/DamienHarper/auditor-eloquent-provider/actions/workflows/ci-1.x.yml/badge.svg)](https://github.com/DamienHarper/auditor-eloquent-provider/actions/workflows/ci-1.x.yml)
[![codecov](https://codecov.io/gh/DamienHarper/auditor-eloquent-provider/branch/main/graph/badge.svg)](https://app.codecov.io/gh/DamienHarper/auditor-eloquent-provider/branch/main)
[![License](https://poser.pugx.org/damienharper/auditor-eloquent-provider/license)](https://packagist.org/packages/damienharper/auditor-eloquent-provider)
[![Total Downloads](https://poser.pugx.org/damienharper/auditor-eloquent-provider/downloads)](https://packagist.org/packages/damienharper/auditor-eloquent-provider)
[![Monthly Downloads](https://poser.pugx.org/damienharper/auditor-eloquent-provider/d/monthly)](https://packagist.org/packages/damienharper/auditor-eloquent-provider)

The purpose of `auditor-eloquent-provider` is to bring the auditing features of [`auditor`](https://github.com/DamienHarper/auditor) to applications using Eloquent ORM (Laravel or standalone via Illuminate Database).


## Architecture
This library implements the two-service architecture defined by the `auditor` core:
- **Auditing services** responsible for collecting audit events from Eloquent model events
- **Storage services** responsible for persisting audit entries to the database

Both services are provided by the `EloquentProvider`.


## EloquentProvider
`EloquentProvider` offers both auditing and storage services for **Eloquent ORM** models.
It creates audit logs for all Eloquent model lifecycle changes:

- inserts, updates and removals, including their diffs and field-level changes.
- many-to-many pivot changes, association and dissociation actions (requires a custom `Pivot` model).
- if available, the user responsible for these changes (and the user impersonating them), their IP address and the
  blame context (an import, a scheduled job…) are recorded.
- sensitive fields can be masked (`#[Mask]`): the change is recorded without its values.
- the entries of related models can be gathered in the history of a root model (`#[AuditRoot]`).
- inside a database transaction, audit entries are inserted in that same transaction, just before it is committed:
  if they cannot be written, the transaction is rolled back.

`EloquentProvider` supports the following RDBMS:
* MySQL
* MariaDB
* PostgreSQL
* SQLite

`EloquentProvider` should work with **any other** database supported by Illuminate Database.
Though, we can only really support the ones we can test with [GitHub Actions](https://github.com/features/actions).

**NOTE:** Bulk operations performed via `Model::query()->update([...])` or `Model::query()->delete()` bypass
Eloquent model events and are therefore **not tracked**.


## Official Documentation
`auditor-eloquent-provider` documentation can be found locally in the [docs/](docs/) folder.

- [Introduction](docs/index.md)
- [Installation](docs/getting-started/installation.md)
- [Quick Start](docs/getting-started/quick-start.md)
- [EloquentProvider](docs/providers/eloquent/index.md)
- [Querying Audits](docs/querying/index.md)


## Version Information
| Version | Status                      | Requirements                                           |
|:--------|:----------------------------|:-------------------------------------------------------|
| 1.x     | Active development :rocket: | PHP >= 8.4, Illuminate Database 11, 12 or 13, auditor >= 5.0|


## Contributing
`auditor-eloquent-provider` is an open source project. Contributions made by the community are welcome.
Send us your ideas, code reviews, pull requests and feature requests to help us improve this project.

Do not forget to provide unit tests when contributing to this project.
See [docs/contributing.md](docs/contributing.md) for setup and guidelines.


## Credits
- Thanks to [all contributors](https://github.com/DamienHarper/auditor-eloquent-provider/graphs/contributors)
- Built on top of the [`auditor`](https://github.com/DamienHarper/auditor) core library by [Damien Harper](https://github.com/DamienHarper)
- Special thanks to [JetBrains](https://www.jetbrains.com/?from=auditor) for their *Licenses for Open Source Development*

## License
`auditor-eloquent-provider` is free to use and is licensed under the [MIT license](http://www.opensource.org/licenses/mit-license.php)
