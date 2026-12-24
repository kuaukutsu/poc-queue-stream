##@ Benchmark

.PHONY: bench bench-redis bench-valkey

bench: ## bench
	$(DOCKER_COMPOSE) run --rm -u $(USER) -w /app \
		-e XDEBUG_MODE=off \
		cli ./vendor/bin/phpbench run ./benchmark --report=aggregate --config=/app/benchmark/phpbench.json

bench-redis: ## bench
	$(DOCKER_COMPOSE) run --rm -u $(USER) -w /app \
		-e XDEBUG_MODE=off \
		cli ./vendor/bin/phpbench run ./benchmark --report=aggregate --group=redis --config=/app/benchmark/phpbench.json

bench-valkey: ## bench
	$(DOCKER_COMPOSE) run --rm -u $(USER) -w /app \
		-e XDEBUG_MODE=off \
		cli ./vendor/bin/phpbench run ./benchmark --report=aggregate --group=valkey --config=/app/benchmark/phpbench.json
