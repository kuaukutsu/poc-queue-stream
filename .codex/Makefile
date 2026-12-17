.PHONY: codex codex_backup codex_restore

CODEX_IMAGE ?= codex-cli:$(AGENT_PROJECT_ID)
CODEX_NAME ?= codex_$(PROJECT_NAME)

##@ CODEX

codex: _codex_volume_create agent-vpn-check agent_secrets ## codex
	@docker build \
	  --build-arg UID=$(USER) \
	  --build-arg PHP_VERSION=$(PHP_VERSION) \
	  --build-arg WORKDIR=/app \
	  --target agent \
	  -t "$(CODEX_IMAGE)" .codex; \
	rc=0; \
	docker run --init --rm -it \
	  -u "$(USER)" \
	  --security-opt seccomp=unconfined \
	  --network "container:$(AGENT_VPN_CONTAINER)" \
	  --mount "type=bind,src=$(AGENT_VPN_RESOLVE_CONF),dst=/etc/resolv.conf,readonly" \
	  --tmpfs "/home/developer/.docker:uid=$(USER),gid=$(USER),mode=0700" \
	  --name $(CODEX_NAME) \
	  -v "$(AGENT_SECRETS_DIR):/run/secrets:ro" \
	  -v "$(CODEX_NAME)_data:/home/developer" \
	  -v "$$(pwd):/app" \
	  -w /app \
	  "$(CODEX_IMAGE)" || rc=$$?; \
	rm -rf "$(AGENT_SECRETS_DIR)"; \
	docker image rm -f "$(CODEX_IMAGE)" >/dev/null 2>&1 || true; \
	exit $$rc

## backup ~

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