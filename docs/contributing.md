---
description: "Contribute to auditor-eloquent-provider: development setup, tests on SQLite, MySQL, MariaDB and PostgreSQL in Docker, coding standards and pull requests."
---

# Contributing

> **How to contribute to auditor-eloquent-provider**

Thank you for your interest in contributing! This guide explains how to set up the development environment and submit contributions.

## 🛠️ Development Setup

### Prerequisites

- Docker and Docker Compose
- Make

### Clone and Install

```bash
git clone https://github.com/DamienHarper/auditor-eloquent-provider.git
cd auditor-eloquent-provider
```

### Run the Tests

```bash
# Run tests with SQLite (default, no external service needed)
make tests

# Run tests with MySQL
make tests db=mysql

# Run tests with PostgreSQL
make tests db=pgsql

# Run tests with MariaDB
make tests db=mariadb

# Run tests with a specific PHP version
make tests php=8.5
```

### Run QA Tools

```bash
# Run all QA tools (rector + cs-fix + phpstan)
make qa

# Run individually
make rector
make cs-fix
make phpstan

# Dry-run rector (preview changes without applying)
make rector-check
```

All commands run inside Docker — no local PHP installation is required.

## 📐 Coding Standards

This project follows [Symfony coding standards](https://symfony.com/doc/current/contributing/code/standards.html) and is enforced by PHP-CS-Fixer. Run `make cs-fix` before submitting a pull request.

## 🏷️ Commit Messages

Use [Conventional Commits](https://www.conventionalcommits.org/):

```
feat: add support for SoftDelete detection in extra_data
fix: ensure pivot events are captured when using shared dispatcher
test: add MySQL integration tests for SchemaManager
docs: document multi-database setup
chore: bump phpunit to ^12.0
```

## 🔄 Pull Request Process

1. **Fork** the repository
2. **Create a branch** from `main`: `git checkout -b feat/my-feature`
3. **Write tests** for any new functionality
4. **Run QA** to ensure your changes pass all checks:
   ```bash
   make qa
   make tests
   ```
5. **Submit a pull request** against `main`

## 🧪 Writing Tests

Tests live in `tests/`. The test suite uses **PHPUnit** and relies on `SchemaSetupTrait` to bootstrap an Eloquent connection.

The database connection is driven by the `DATABASE_URL` environment variable (set automatically by Make targets). Tests fall back to SQLite `:memory:` when `DATABASE_URL` is not set.

```bash
# Run a specific test class
make tests args='--filter=SchemaManagerTest'

# Run with coverage
make tests-coverage
```

## 📖 Documentation Contributions

The documentation lives in the `docs/` directory, in Markdown. The [documentation site](https://damienharper.github.io/auditor-docs/)
publishes it from the highest tag of each major, and the
[writing rules](https://github.com/DamienHarper/auditor-docs/blob/master/CONTRIBUTING-DOCS.md) are shared by all
the auditor packages.

### Adding a New Page

1. Create the `.md` file in the section it belongs to; its first `# Heading` is its title.
2. Give it a front matter `description` (one sentence, 160 characters at most).
3. Add it to `docs/sidebar.json`.
4. Link it from the related pages, with relative links to the `.md` files.
5. If you move or remove a page, map its former path to its new one in `docs/redirects.json`.

### Generated Blocks

The options table of [Configuration](providers/eloquent/configuration.md) is generated from the code: names, allowed
types and defaults of the provider options, with the description given by `setInfo()` in
`Configuration::configureOptions()`. It sits between a `<!-- reference:options -->` line and a `<!-- /reference -->`
line: do not edit it by hand. After changing an option, run:

```bash
composer docs:reference
```

`DocsReferenceTest` fails while the table is not up to date.

A pull request that changes `docs/` builds the site with it and checks every link (`docs-check` workflow); the
built site is attached to the run. To preview locally, from a clone of
[auditor-docs](https://github.com/DamienHarper/auditor-docs) next to this repository:

```bash
DOCS_LOCAL=auditor-eloquent-provider=../auditor-eloquent-provider/docs npm run dev
```

### Style Guide

- One task or one subject per page, with a complete code example (its `use` statements included).
- Tables for options and parameters, GitHub alerts (`> [!WARNING]`) for warnings.
- No information only in an image or a diagram.

## 📋 Supported PHP Versions

| PHP Version | Status    |
|-------------|-----------|
| 8.4         | ✅ Tested |
| 8.5         | ✅ Tested |

## 📝 License

By contributing, you agree that your contributions will be licensed under the [MIT License](https://opensource.org/licenses/MIT).

---

## Related Projects

- **[auditor](https://github.com/DamienHarper/auditor)** — Core library
- **[auditor-bundle](https://github.com/DamienHarper/auditor-bundle)** — Symfony bundle
