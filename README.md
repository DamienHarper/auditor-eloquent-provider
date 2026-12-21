# auditor-eloquent-provider [![Tweet](https://img.shields.io/twitter/url/http/shields.io.svg?style=social)](https://twitter.com/intent/tweet?text=auditor-eloquent-provider,%20Eloquent%20ORM%20audit%20logs%20made%20easy.&url=https://github.com/DamienHarper/auditor-eloquent-provider&hashtags=auditor)

[![Latest Stable Version](https://poser.pugx.org/damienharper/auditor-eloquent-provider/v/stable)](https://packagist.org/packages/damienharper/auditor-eloquent-provider)
[![Latest Unstable Version](https://poser.pugx.org/damienharper/auditor-eloquent-provider/v/unstable)](https://packagist.org/packages/damienharper/auditor-eloquent-provider)
[![auditor-eloquent-provider 1.x CI](https://github.com/DamienHarper/auditor-eloquent-provider/actions/workflows/ci-1.x.yml/badge.svg)](https://github.com/DamienHarper/auditor-eloquent-provider/actions/workflows/ci-1.x.yml)
[![codecov](https://codecov.io/gh/DamienHarper/auditor-eloquent-provider/branch/main/graph/badge.svg)](https://app.codecov.io/gh/DamienHarper/auditor-eloquent-provider/branch/main)
[![License](https://poser.pugx.org/damienharper/auditor-eloquent-provider/license)](https://packagist.org/packages/damienharper/auditor-eloquent-provider)
[![Total Downloads](https://poser.pugx.org/damienharper/auditor-eloquent-provider/downloads)](https://packagist.org/packages/damienharper/auditor-eloquent-provider)
[![Monthly Downloads](https://poser.pugx.org/damienharper/auditor-eloquent-provider/d/monthly)](https://packagist.org/packages/damienharper/auditor-eloquent-provider)
[![Sponsor](https://img.shields.io/badge/sponsor-DamienHarper-ea4aaa?logo=githubsponsors&logoColor=white)](https://github.com/sponsors/DamienHarper)

`auditor-eloquent-provider` brings the auditing features of [`auditor`](https://github.com/DamienHarper/auditor) to applications using [Eloquent ORM](https://laravel.com/docs/eloquent), in Laravel or standalone through Illuminate Database.

It records every insert, update, removal and many-to-many change of the audited models in audit
tables, and provides a reader to query them. Inside a database transaction, the audit entries are
written in that same transaction, just before it is committed: if they cannot be written, the
transaction is rolled back. Outside a transaction, they are written right away. It supports MySQL,
MariaDB, PostgreSQL and SQLite, and should work with the other databases of Illuminate Database,
which are not tested.

- **Laravel application?** Install [`auditor-laravel`](https://github.com/DamienHarper/auditor-laravel) instead:
  it requires this package and wires everything (configuration, Artisan commands, viewer). Laravel 13 is required:
  `auditor` 5 needs Symfony 8.1 components, which Laravel 11 and 12 cannot install. Illuminate Database 11 and 12
  remain supported for standalone use.
- **Bulk queries are not audited:** `Model::query()->update([...])` and `Model::query()->delete()` bypass the
  Eloquent model events. Many-to-many changes are audited through a custom `Pivot` model.


## Using an AI coding agent?
This package ships an [Agent Skill](https://agentskills.io) in [`skills/auditor-eloquent-provider/`](skills/auditor-eloquent-provider/SKILL.md)
(`vendor/damienharper/auditor-eloquent-provider/skills/` once installed) describing the provider. The copy in `vendor/` matches your installed version; the marketplace serves the current major.
With Claude Code:
```
/plugin marketplace add DamienHarper/auditor
/plugin install auditor-eloquent-provider@auditor
```
The documentation is also available as [llms.txt](https://damienharper.github.io/auditor-docs/llms.txt).


## Official Documentation
`auditor-eloquent-provider` documentation can be found [here](https://damienharper.github.io/auditor-docs/auditor-eloquent-provider) or locally in the [docs/](docs/) folder.


## Version Information
| Version | Status                      | Requirements                                                 |
|:--------|:----------------------------|:-------------------------------------------------------------|
| 1.x     | Active development :rocket: | PHP >= 8.4, Illuminate Database 11, 12 or 13, auditor >= 5.2 |

Changelog is available in the [releases](https://github.com/DamienHarper/auditor-eloquent-provider/releases).


## Sponsoring

auditor is free and MIT licensed. If you or your company rely on it, [sponsoring its development](https://github.com/sponsors/DamienHarper)
keeps it maintained and up to date with each Symfony, Laravel, Doctrine and PHP release. Organizations can sponsor
from their GitHub account and are billed by GitHub. See the [sponsors of auditor](https://damienharper.github.io/auditor-docs/sponsors).

## Contributing
`auditor-eloquent-provider` is an open source project. Contributions made by the community are welcome.
Send us your ideas, code reviews, pull requests and feature requests to help us improve this project.

Do not forget to provide unit tests when contributing to this project.
See [docs/contributing.md](docs/contributing.md) for setup and guidelines.


## Credits
- Thanks to [all contributors](https://github.com/DamienHarper/auditor-eloquent-provider/graphs/contributors)
- Special thanks to [JetBrains](https://www.jetbrains.com/?from=auditor) for their *Licenses for Open Source Development*

## License
`auditor-eloquent-provider` is free to use and is licensed under the [MIT license](http://www.opensource.org/licenses/mit-license.php)
