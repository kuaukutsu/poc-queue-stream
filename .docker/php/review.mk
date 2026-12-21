.PHONY: psalm phpstan phpcs phpcbf phpfix rector

##@ REVIEW TOOLS

psalm: ## psalm
	$(DOCKER_RUN) \
		ghcr.io/kuaukutsu/php:${PHP_VERSION}-cli \
		./vendor/bin/psalm --php-version=${PHP_VERSION} --no-cache

phpstan: ## phpstan
	$(DOCKER_RUN) \
		ghcr.io/kuaukutsu/php:${PHP_VERSION}-cli \
		./vendor/bin/phpstan analyse -c phpstan.neon

phpcs: ## php code snifferphp: detect violations of a defined coding standard
	$(DOCKER_RUN) \
		ghcr.io/kuaukutsu/php:${PHP_VERSION}-cli \
		./vendor/bin/phpcs

phpcbf: ## php code sniffer: automatically correct
	$(DOCKER_RUN) \
		ghcr.io/kuaukutsu/php:${PHP_VERSION}-cli \
		./vendor/bin/phpcbf

phpfix: ## php cs fixer: automatically correct
	$(DOCKER_RUN) \
		ghcr.io/kuaukutsu/php:${PHP_VERSION}-cli \
		./vendor/bin/php-cs-fixer fix

phpcheck: ## php cs fixer: dry-run
	$(DOCKER_RUN) \
		ghcr.io/kuaukutsu/php:${PHP_VERSION}-cli \
		./vendor/bin/php-cs-fixer fix --dry-run --diff

rector: ## rector
	$(DOCKER_RUN) \
		ghcr.io/kuaukutsu/php:${PHP_VERSION}-cli \
		./vendor/bin/rector

review: # review: PHP CS Fixer + PHP CodeSniffer + Psalm + PHPStan
	$(MAKE) phpfix
	- $(MAKE) phpcs
	- $(MAKE) psalm
	- $(MAKE) phpstan
