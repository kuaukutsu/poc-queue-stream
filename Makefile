PHP_VERSION ?= 8.3
PROJECT_NAME ?= poc-queue-stream
VERSION ?= $$(git rev-parse --verify HEAD)
USER = $(shell id -u)
ARGS = $(filter-out $@,$(MAKECMDGOALS))
DOCKER_RUN = docker run --init -it --rm -u ${USER} -v "$$(pwd):/app" -w /app
DOCKER_COMPOSE = USER=$(USER) docker compose -f ./docker-compose.yml

# https://marmelab.com/blog/2016/02/29/auto-documented-makefile.html
.PHONY: help
.DEFAULT_GOAL := help

help: ## Display this help screen
	@awk 'BEGIN {FS = ":.*##"; printf "\nUsage:\n  make \033[36m<target>\033[0m\n"} /^[a-zA-Z_-]+:.*?##/ { printf "  \033[36m%-15s\033[0m %s\n", $$1, $$2 } /^##@/ { printf "\n\033[1m%s\033[0m\n", substr($$0, 5) } ' $(MAKEFILE_LIST)

# Спец-правило, чтобы Makefile не ругался на неизвестные команды (аргументы)
%:
	@:

## PHP

-include .docker/php/asdf.mk
-include .docker/php/composer.mk
-include .docker/php/review.mk
-include .docker/php/tests.mk

## AI

-include .agents/agent.mk
#-include .claude/Makefile
#-include .claude/herdr.mk
-include .codex/Makefile
-include .codex/herdr.mk

## Serve

up: ## Run server
	$(DOCKER_COMPOSE) --profile serve up -d

stop: ## Stop server
	$(DOCKER_COMPOSE) --profile serve stop

restart: ## Restart server
	$(DOCKER_COMPOSE) --profile serve restart

down: stop ## Down server
	$(DOCKER_COMPOSE) down --remove-orphans

build: ## Build cli, redis, valkey
	- $(DOCKER_COMPOSE) build cli
	- $(DOCKER_COMPOSE) build redis
	- $(DOCKER_COMPOSE) build valkey

remove: down _image_remove _container_remove _volume_remove

## Application

app: ## shell
	$(DOCKER_COMPOSE) run --rm -u $(USER) -w /tests/simulation cli

publisher: ## publisher --schema=high
	$(DOCKER_COMPOSE) run --rm -u $(USER) -w /tests/simulation cli \
		php publisher.php --schema=high

consumer: ## consumer --schema=high
	$(DOCKER_COMPOSE) run --rm -u $(USER) -w /tests/simulation cli \
		php worker.php --schema=high

## Benchmark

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

## private

_image_remove:
	docker image rm -f \
		queue_stream-cli \
		queue_stream-redis \
		queue_stream-valkey

_container_remove:
	docker rm -f \
		queue_stream_redis \
		queue_stream_inside \
		queue_stream_valkey

_volume_remove:
	docker volume rm -f \
		queue_stream_vredis \
		queue_stream_vvalkey
