.PHONY: claude claude_backup claude_restore

CLAUDE_IMAGE ?= claude-cli:$(AGENT_PROJECT_ID)
CLAUDE_NAME ?= claude-$(PROJECT_NAME)

##@ CLAUDE

claude: _claude_volume_create agent-vpn-check agent_secrets ## claude
	@docker build \
	  --build-arg UID=$(USER) \
	  --build-arg PHP_VERSION=$(PHP_VERSION) \
	  --build-arg WORKDIR=/app \
	  --target agent \
	  -t "$(CLAUDE_IMAGE)" .claude; \
	rc=0; \
	docker run --init --rm -it \
	  -u "$(USER)" \
	  --network "container:$(AGENT_VPN_CONTAINER)" \
	  --mount "type=bind,src=$(AGENT_VPN_RESOLVE_CONF),dst=/etc/resolv.conf,readonly" \
	  --tmpfs "/home/developer/.docker:uid=$(USER),gid=$(USER),mode=0700" \
	  --name $(CLAUDE_NAME) \
	  -v "$(AGENT_SECRETS_DIR):/run/secrets:ro" \
	  -v "$(CLAUDE_NAME)_data:/home/developer" \
	  -v "$$(pwd):/app" \
	  -w /app \
	  "$(CLAUDE_IMAGE)" || rc=$$?; \
	rm -rf "$(AGENT_SECRETS_DIR)"; \
	docker image rm -f "$(CLAUDE_IMAGE)" >/dev/null 2>&1 || true; \
	exit $$rc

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