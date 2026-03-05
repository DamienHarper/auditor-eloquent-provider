SHELL=/bin/bash

PHP_VERSION ?= 8.4
DB ?= sqlite

.PHONY: tests qa cs cs-fix phpstan rector

tests:
	vendor/bin/phpunit --no-coverage $(if $(args),$(args),)

tests-coverage:
	XDEBUG_MODE=coverage vendor/bin/phpunit $(if $(args),$(args),)

qa: rector cs-fix phpstan

cs:
	tools/php-cs-fixer/vendor/bin/php-cs-fixer fix --using-cache=no --verbose --dry-run --allow-unsupported-php-version=yes

cs-fix:
	tools/php-cs-fixer/vendor/bin/php-cs-fixer fix --using-cache=no --verbose --allow-unsupported-php-version=yes

phpstan:
	tools/phpstan/vendor/bin/phpstan --memory-limit=1G --ansi analyse

rector:
	tools/rector/vendor/bin/rector

rector-check:
	tools/rector/vendor/bin/rector --dry-run
