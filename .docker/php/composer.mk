##@ COMPOSER

ci: ## composer install
	$(DOCKER_RUN) -e TINI_SUBREAPER=true \
		composer:latest \
		composer install --optimize-autoloader --ignore-platform-reqs

cu: ## composer update
	$(DOCKER_RUN) -e TINI_SUBREAPER=true \
		composer:latest \
		composer update --no-cache --ignore-platform-reqs

cr: ## composer require
	$(DOCKER_RUN) -e TINI_SUBREAPER=true \
		composer:latest \
		composer require $(ARGS) --ignore-platform-reqs

cs: ## composer show
	$(DOCKER_RUN) -e TINI_SUBREAPER=true \
		composer:latest \
		composer show $(ARGS) --ignore-platform-reqs

csg: ## composer suggest
	$(DOCKER_RUN) -e TINI_SUBREAPER=true \
		composer:latest \
		composer suggest $(ARGS)

cd: ## composer dump-autoload
	$(DOCKER_RUN) -e TINI_SUBREAPER=true \
		composer:latest \
		composer dump-autoload