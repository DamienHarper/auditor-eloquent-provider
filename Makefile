# Default values
php ?= 8.4
db ?= sqlite
args ?=

# Allowed PHP versions
valid_php_versions = 8.4 8.5

# list of config files to provide to docker compose
compose_files = -f tools/docker/compose.yaml

# Set the DATABASE_URL and dedicated compose file based on the selected database
ifeq ($(db),mysql)
  DATABASE_URL = "mysql://auditor:password@mysql/auditor?serverVersion=8&charset=utf8mb4"
  compose_files += -f tools/docker/compose.mysql.yaml
else ifeq ($(db),pgsql)
  DATABASE_URL = "pgsql://postgres:password@pgsql/auditor?serverVersion=15&charset=utf8"
  compose_files += -f tools/docker/compose.pgsql.yaml
else ifeq ($(db),mariadb)
  DATABASE_URL = "mysql://auditor:password@mariadb/auditor?serverVersion=11&charset=utf8mb4"
  compose_files += -f tools/docker/compose.mariadb.yaml
else ifeq ($(db),sqlite)
  DATABASE_URL = "sqlite:///:memory:"
else
  $(error Unknown database type: $(db))
endif

# Help target
.PHONY: help
help:
	@echo "Usage: make <target> [php=<php_version>] [db=<database>] [args=<args>]"
	@echo ""
	@echo "Targets:"
	@echo "  tests        - Run the test suite using PHPUnit."
	@echo "  cs-fix       - Run PHP-CS-Fixer to fix coding standards issues."
	@echo "  phpstan      - Run PHPStan for static code analysis."
	@echo "  rector       - Run Rector to apply code transformations."
	@echo "  rector-check - Run Rector in dry-run mode."
	@echo "  qa           - Run rector, cs-fix and phpstan."
	@echo ""
	@echo "Options:"
	@echo "  php      - PHP version to use (default: $(php)). Supported: $(valid_php_versions)"
	@echo "  db       - Database type (default: $(db)). Supported: sqlite, mysql, pgsql, mariadb"
	@echo "  args     - Additional arguments:"
	$(eval $(call set_args,tests))
	@echo "             Defaults for 'tests' target:        $(args)"
	$(eval $(call set_args,phpstan))
	@echo "             Defaults for 'phpstan' target:      $(args)"
	$(eval $(call set_args,cs-fix))
	@echo "             Defaults for 'cs-fix' target:       $(args)"
	$(eval $(call set_args,rector))
	@echo "             Defaults for 'rector' target:       $(args)"
	@echo ""
	@echo "Examples:"
	@echo "  make tests php=8.4 db=mysql"
	@echo "  make tests php=8.4 db=pgsql"
	@echo "  make cs-fix"
	@echo "  make phpstan"
	@echo "  make tests args='--filter=TestClassName'"
	@echo ""
	@echo "Note: Ensure that the PHP version is one of: $(valid_php_versions)"

# Common target setup
define common_setup
	@rm -f composer.lock
	@PHP_VERSION=$(php) DATABASE_URL=$(DATABASE_URL) \
	sh -c "docker compose $(compose_files) run --rm --remove-orphans php-cli composer install --quiet"
endef

# Run PHPUnit target
.PHONY: tests
tests: validate_php
	$(eval $(call set_args,tests))
	$(call common_setup)
	PHP_VERSION=$(php) DATABASE_URL=$(DATABASE_URL) \
	sh -c "docker compose $(compose_files) run --rm --remove-orphans php-cli vendor/bin/phpunit $(args)"

# Run PHPStan target
.PHONY: phpstan
phpstan: validate_php
	$(eval $(call set_args,phpstan))
	$(call common_setup)
	@PHP_VERSION=$(php) DATABASE_URL=$(DATABASE_URL) \
	sh -c "docker compose $(compose_files) run --rm --remove-orphans php-cli composer install --working-dir=tools/phpstan --quiet"
	PHP_VERSION=$(php) \
	sh -c "docker compose $(compose_files) run --rm --remove-orphans php-cli tools/phpstan/vendor/bin/phpstan $(args)"

# Run PHP-CS-Fixer target
.PHONY: cs-fix
cs-fix: validate_php
	$(eval $(call set_args,cs-fix))
	$(call common_setup)
	@PHP_VERSION=$(php) DATABASE_URL=$(DATABASE_URL) \
	sh -c "docker compose $(compose_files) run --rm --remove-orphans php-cli composer install --working-dir=tools/php-cs-fixer --quiet"
	PHP_VERSION=$(php) \
	sh -c "docker compose $(compose_files) run --rm --remove-orphans php-cli tools/php-cs-fixer/vendor/bin/php-cs-fixer $(args)"

# Run Rector target
.PHONY: rector
rector: validate_php
	$(eval $(call set_args,rector))
	$(call common_setup)
	@PHP_VERSION=$(php) DATABASE_URL=$(DATABASE_URL) \
	sh -c "docker compose $(compose_files) run --rm --remove-orphans php-cli composer install --working-dir=tools/rector --quiet"
	PHP_VERSION=$(php) \
	sh -c "docker compose $(compose_files) run --rm --remove-orphans php-cli tools/rector/vendor/bin/rector $(args)"

# Run Rector in dry-run mode
.PHONY: rector-check
rector-check: validate_php
	$(eval $(call set_args,rector))
	$(call common_setup)
	@PHP_VERSION=$(php) DATABASE_URL=$(DATABASE_URL) \
	sh -c "docker compose $(compose_files) run --rm --remove-orphans php-cli composer install --working-dir=tools/rector --quiet"
	PHP_VERSION=$(php) \
	sh -c "docker compose $(compose_files) run --rm --remove-orphans php-cli tools/rector/vendor/bin/rector $(args) --dry-run"

# Run QA targets
.PHONY: qa
qa: rector cs-fix phpstan

# Validate PHP version
validate_php:
	@if ! echo "$(valid_php_versions)" | grep -qw "$(php)"; then \
		echo "Error: Invalid PHP version: php=$(php)"; \
		echo "Allowed PHP versions: $(valid_php_versions)"; \
		exit 1; \
	fi

# Set default args for each target
define set_args
  ifeq ($(1),tests)
    args := --colors=always --no-coverage --display-deprecations
  else ifeq ($(1),phpstan)
    args := analyse src --memory-limit=1G --ansi
  else ifeq ($(1),cs-fix)
    args := fix --using-cache=no --verbose --ansi
  else ifeq ($(1),rector)
    args :=
  endif
endef
