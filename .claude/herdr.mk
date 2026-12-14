.PHONY: hc_claude hc_claude_add hc_claude_rm hc_claude_run hc_claude_attach

NAME ?= claude

##@ CLAUDE HERDR

hc_claude: ## herdr agent=claude
	HERDR_AGENT=claude docker exec -it \
      -u $(USER) \
      -w /app \
      $(CLAUDE_NAME) \
      claude

hc_claude_add: ## connect running claude container to herdr as a machine
	@docker inspect -f '{{.State.Running}}' $(CLAUDE_NAME) 2>/dev/null | grep -q true \
	  || { echo "container $(CLAUDE_NAME) is not running (make claude first)"; exit 1; }
	hc machine add --name $(CLAUDE_NAME) --install \
	  --via 'docker exec -i -u $(USER) -w /app $(CODEX_NAME) /usr/local/bin/agent.sh sh -c'

hc_claude_rm: ## forget the machine (does not stop remote terminals)
	hc machine rm $(CLAUDE_NAME)

hc_claude_run: ## start claude in a herdr terminal and return
	-hc run --bg --rm --on $(CLAUDE_NAME) --cwd /app --name $(NAME) claude

hc_claude_attach: hc_claude_run ## start claude (if needed) and attach to it
	hc attach $(CLAUDE_NAME)/$(NAME)