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

## ⚡ Performance

Two guards catch a performance regression before a release: a test that counts statements, and benchmarks.

### Statement count tests

Time is noisy, the number of statements is not. `tests/Persistence/StatementCountTest.php` counts the statements prepared and executed on the audit tables (and every read) for each scenario (one create or several outside of a transaction, creates, updates, removals and attachments in a transaction, models with roots) and each `batch_size`, and compares them with exact values. A change that prepares a statement again for each change, or reads once per model, fails this test on every platform before any benchmark shows it; a change that saves a statement updates the expected values. The counts come from `tests/Fixtures/StatementLog`, installed on the PDO connection (`PDO::ATTR_STATEMENT_CLASS`).

### Benchmarks

`benchmarks/DirectQueryBench.php` (`composer bench:direct-queries`) measures the `direct_queries` option, apart. `benchmarks/AuditBench.php` (PHPBench) measures the auditing of model events: creates in a transaction and outside of any transaction (`benchInsertAutoCommit`, the cost per change), updates, removals and pivot attachments, each next to a `…WithoutAuditor` twin that runs the same writes without auditor (the difference is the cost of auditing).

```bash
composer bench                                    # run (in-memory SQLite)
XDEBUG_MODE=off composer bench:baseline           # on the base branch: store a baseline tagged "before"
XDEBUG_MODE=off composer bench:compare            # on your branch: compare with it
composer bench -- --filter=benchInsertAutoCommit  # one subject
```

- `BENCH_N`: models per subject (default `50`).
- `BENCH_BATCH_SIZE`: the `batch_size` option (`0`, a size, or `auto`; default: the provider's, `auto`).
- `BENCH_DATABASE_URL`: a database server instead of in-memory SQLite, e.g. `pgsql://postgres:postgres@127.0.0.1:5432/auditor` or `mysql://root:password@127.0.0.1:3306/auditor`. Every table of that database is dropped first: use a disposable one.

Compare back to back, on the same machine, with the same `BENCH_N` and `XDEBUG_MODE=off`: a difference is meaningful when it exceeds the `rstdev` of both runs.

### Benchmarks in CI

The `Benchmarks` workflow (`.github/workflows/bench.yml`) runs on every pull request that changes `src/`, `benchmarks/`, `composer.json` or `phpbench.json`: it checks out the base branch next to the pull request, gives it the benchmarks and the dependencies of the pull request, and runs both back to back on the same runner, on SQLite, MySQL and PostgreSQL with `batch_size: 'auto'`. `benchmarks/report.php` compares the median times of the two runs: the table goes into the job summaries and into a comment of the pull request, updated on each push (not for a pull request from a fork, whose token cannot comment).

- A subject is flagged `⚠️ slower` when it is slower by more than 15 % **and** by more than the noise (the larger relative standard deviation of the two runs). The `…WithoutAuditor` subjects do not run the code of the package: their difference is the noise of the runner, they are never flagged.
- The workflow never fails on a slower subject: GitHub runners are noisy. Measure a flagged subject again locally, back to back, before drawing a conclusion.
- **Before a release**, run it by hand (Actions → Benchmarks → Run workflow) with `base` set to the previous release tag, `base_requires` set to the upstream packages of that release (e.g. `damienharper/auditor:5.2.0`, so that a change of the core shows too) and `full` on: MariaDB and `batch_size: 0` are added to the matrix.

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
