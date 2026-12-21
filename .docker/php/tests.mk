.PHONY: tests infection

TESTS_IMAGE ?= tests-cli:$(AGENT_PROJECT_ID)

##@ TESTS TOOLS

tests: ## unit tests
	docker build \
		--build-arg PHP_VERSION=$(PHP_VERSION) \
		--build-arg USER=$(USER) \
		--build-arg WORKDIR=/app \
		--target tests \
		-t $(TESTS_IMAGE) .docker/php/cli
	@rc=0; \
	docker run --init -it --rm \
		--add-host=host.docker.internal:host-gateway \
		-u $(USER) \
		-v "$$(pwd):/app" \
		-w /app \
		$(TESTS_IMAGE) ./vendor/bin/testo|| rc=$$?; \
	docker image rm -f "$(TESTS_IMAGE)" >/dev/null 2>&1 || true; \
	exit $$rc

infection: ## infection tests
	docker build \
		--build-arg PHP_VERSION=$(PHP_VERSION) \
		--build-arg USER=$(USER) \
		--build-arg WORKDIR=/app \
		--target tests \
		-t $(TESTS_IMAGE) .docker/php/cli
	@rc=0; \
	docker run --init -it --rm \
		--add-host=host.docker.internal:host-gateway \
		-u $(USER) \
		-v "$$(pwd):/app" \
		-w /app \
		$(TESTS_IMAGE) ./vendor/bin/infection --test-framework=testo -v || rc=$$?; \
	docker image rm -f "$(TESTS_IMAGE)" >/dev/null 2>&1 || true; \
	exit $$rc