.PHONY: hc_codex hc_codex_add hc_codex_rm hc_codex_run hc_codex_attach

NAME ?= codex

##@ CODEX HERDR

hc_codex: ## herdr agent=codex
	HERDR_AGENT=codex docker exec -it \
      -u $(USER) \
      -w /app \
      $(CODEX_NAME) \
      codex

hc_codex_add: ## connect running codex container to herdr as a machine
	@docker inspect -f '{{.State.Running}}' $(CODEX_NAME) 2>/dev/null | grep -q true \
	  || { echo "container $(CODEX_NAME) is not running (make codex first)"; exit 1; }
	hc machine add --name $(CODEX_NAME) --install \
	  --via 'docker exec -i -u $(USER) -w /app $(CODEX_NAME) /usr/local/bin/agent.sh sh -c'

hc_codex_rm: ## forget the machine (does not stop remote terminals)
	hc machine rm $(CODEX_NAME)

hc_codex_run: ## start codex in a herdr terminal and return
	-hc run --bg --rm --on $(CODEX_NAME) --cwd /app --name $(NAME) codex

hc_codex_attach: hc_codex_run ## start codex (if needed) and attach to it
	hc attach $(CODEX_NAME)/$(NAME)