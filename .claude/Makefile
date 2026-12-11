.PHONY: claude aherdr claude_backup claude_restore

CLAUDE_IMAGE ?= claude-cli:$(AGENT_PROJECT_ID)
CLAUDE_NAME ?= claude_$(PROJECT_NAME)

claude: _claude_volume_create agent-vpn-check ## claude
	docker build \
	  --build-arg UID=$(USER) \
	  --build-arg PHP_VERSION=$(PHP_VERSION) \
	  --build-arg WORKDIR=/app \
	  --target cli \
	  -t "$(CLAUDE_IMAGE)" .claude
	@rc=0; \
	docker run --init --rm -it \
	  -u "$(USER)" \
	  --network "container:$(AGENT_VPN_CONTAINER)" \
	  --mount "type=bind,src=$(AGENT_VPN_RESOLVE_CONF),dst=/etc/resolv.conf,readonly" \
	  --name $(CLAUDE_NAME) \
	  $(if $(wildcard .claude/local.env),--env-file .claude/local.env) \
	  -v "$(CLAUDE_NAME)_data:/home/developer" \
	  -v "$$(pwd):/app" \
	  -w /app \
	  "$(CLAUDE_IMAGE)" || rc=$$?; \
	docker image rm -f "$(CLAUDE_IMAGE)" >/dev/null 2>&1 || true; \
	exit $$rc

aherdr: ## herdr agent=claude
	HERDR_AGENT=claude docker exec -it \
      -u $(USER) \
      -w /app \
      $(CLAUDE_NAME) \
      claude

claude_backup:
	mkdir -p .claude/backup
	docker run --rm -u "$(USER)" \
		-v "$(CLAUDE_NAME)_data:/data:ro" \
		-v "$(CURDIR)/.claude/backup:/backup" \
		-v "$(CURDIR)/.agents/backup.sh:/backup.sh:ro" \
		alpine sh /backup.sh /backup/claude.tar.gz /data

claude_restore:
	test -f .claude/backup/claude.tar.gz
	docker run --rm -u "$(USER)" \
		-v "$(CLAUDE_NAME)_data:/data" \
		-v "$(CURDIR)/.claude/backup:/backup:ro" \
		-v "$(CURDIR)/.agents/restore.sh:/restore.sh:ro" \
		alpine sh /restore.sh /backup/claude.tar.gz /data

# private

_claude_volume_create:
	docker volume create $(CLAUDE_NAME)_data

_claude_volume_remove:
	docker volume rm -f $(CLAUDE_NAME)_data