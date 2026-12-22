##@ Benchmark

.PHONY: bench bench-redis bench-valkey

bench: ## bench
	$(DOCKER_COMPOSE) run --rm -u $(USER) -w / \
		-e XDEBUG_MODE=off \
		cli ./vendor/bin/phpbench run ./benchmark --report=aggregate --config=/benchmark/phpbench.json

bench-redis: ## bench
	$(DOCKER_COMPOSE) run --rm -u $(USER) -w / \
		-e XDEBUG_MODE=off \
		cli ./vendor/bin/phpbench run ./benchmark --report=aggregate --group=redis --config=/benchmark/phpbench.json

bench-valkey: ## bench
	$(DOCKER_COMPOSE) run --rm -u $(USER) -w / \
		-e XDEBUG_MODE=off \
		cli ./vendor/bin/phpbench run ./benchmark --report=aggregate --group=valkey --config=/benchmark/phpbench.json
