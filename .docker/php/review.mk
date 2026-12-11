.PHONY: psalm phpstan phpcs phpcbf rector tests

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

rector: ## rector
	$(DOCKER_RUN) \
		ghcr.io/kuaukutsu/php:${PHP_VERSION}-cli \
		./vendor/bin/rector

tests: ## unit tests
	$(DOCKER_RUN) \
		ghcr.io/kuaukutsu/php:${PHP_VERSION}-cli \
		./vendor/bin/testo

review: # review: code snifferphp + psalm + phpstan
	- make phpcs
	- make psalm
	- make phpstan