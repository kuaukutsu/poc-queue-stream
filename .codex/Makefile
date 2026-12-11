.PHONY: codex oherdr codex_backup codex_restore

CODEX_IMAGE ?= codex-cli:$(AGENT_PROJECT_ID)
CODEX_NAME ?= codex_$(PROJECT_NAME)

codex: _codex_volume_create agent-vpn-check ## codex
	docker build \
	  --build-arg UID=$(USER) \
	  --build-arg PHP_VERSION=$(PHP_VERSION) \
	  --build-arg WORKDIR=/app \
	  --target cli \
	  -t "$(CODEX_IMAGE)" .codex
	@rc=0; \
	docker run --init --rm -it \
	  -u "$(USER)" \
	  --network "container:$(AGENT_VPN_CONTAINER)" \
	  --mount "type=bind,src=$(AGENT_VPN_RESOLVE_CONF),dst=/etc/resolv.conf,readonly" \
	  --name $(CODEX_NAME) \
	  $(if $(wildcard .codex/local.env),--env-file .codex/local.env) \
	  -v "$(CODEX_NAME)_data:/home/developer" \
	  -v "$$(pwd):/app" \
	  -w /app \
	  "$(CODEX_IMAGE)" || rc=$$?; \
	docker image rm -f "$(CODEX_IMAGE)" >/dev/null 2>&1 || true; \
	exit $$rc

oherdr: ## herdr agent=codex
	HERDR_AGENT=codex docker exec -it \
      -u $(USER) \
      -w /app \
      $(CODEX_NAME) \
      codex

codex_backup:
	mkdir -p .codex/backup
	docker run --rm -u "$(USER)" \
		-v "$(CODEX_NAME)_data:/data:ro" \
		-v "$(CURDIR)/.codex/backup:/backup" \
		-v "$(CURDIR)/.agents/backup.sh:/backup.sh:ro" \
		alpine sh /backup.sh /backup/codex.tar.gz /data

codex_restore:
	test -f .codex/backup/codex.tar.gz
	docker run --rm -u "$(USER)" \
		-v "$(CODEX_NAME)_data:/data" \
		-v "$(CURDIR)/.codex/backup:/backup:ro" \
		-v "$(CURDIR)/.agents/restore.sh:/restore.sh:ro" \
		alpine sh /restore.sh /backup/codex.tar.gz /data

# private

_codex_volume_create:
	docker volume create $(CODEX_NAME)_data

_codex_volume_remove:
	docker volume rm -f $(CODEX_NAME)_data