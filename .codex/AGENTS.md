# Repository Guidelines

## Project Overview

- `kuaukutsu/poc-queue-stream` is a PHP 8.3+ library for publishing and consuming tasks through Redis Streams. It supports Redis and Valkey and uses `amphp/redis` and `kuaukutsu/queue-core`.
- Start with `src/Builder.php`, `src/Publisher.php`, and `src/Consumer.php` for the library entry points. Stream operations and consumer workflows live in `src/internal/`.

## Documentation

- Keep feature specs and implementation plans local under `.codex/`. Use `.codex/superpowers/specs/` and `.codex/superpowers/plans/` for Superpowers documents. These are working documents for implementation. After release, the code is the source of truth for feature behavior.
- Record lasting decisions and principles in ADRs, PDRs, or DDRs. Store these records in the tracked `docs/` directory.

## Development and Verification

- Install dependencies with `composer install`. Consult [.agents/hooks/guide.md](../.agents/hooks/guide.md) for queue changes, Testo, static analysis and service checks, including when hooks are disabled.
- Optional Git, sh and jq hooks summarize the current checkout and suggest relevant guide entries. Review the scripts and enable them via `/hooks`. Run `sh .agents/hooks/test.sh` after changes. Suggestions never certify that checks passed.

## Security & Configuration

Do not commit credentials or populated local environment files. Keep secrets in the documented local env files and provide only placeholder values in examples. Avoid weakening VPN checks or exposing credentials in image build output.

## GitHub CLI

- Use `gh` for GitHub and pull request operations. The container entrypoint exports `GH_TOKEN` from `/run/secrets/agent.env` to the process started by `docker run` and calls `gh auth setup-git` to configure the Git credential helper.
- The Herdr bridge in `.codex/herdr.mk` launches through `docker exec`, which starts with the container's configured environment. Use an inherited `GH_TOKEN` when available. Otherwise read only that entry from `/run/secrets/agent.env` and pass it to the command environment. Verify access with `gh repo view` before starting an interactive login.
- Keep the token in the command environment and out of logs, command arguments, and repository files. Use the same environment with `gh auth git-credential` for HTTPS Git authentication. If `origin` uses SSH, set an HTTPS push URL for the Git invocation with `git -c remote.origin.pushurl=https://github.com/OWNER/REPO.git push -u origin HEAD`.

## Communication Guidelines

- write all code and code comments in English
- communicate with the user in Russian

## PHP Subagents

- Delegate PHP implementation to `php_engineer`.
- Delegate PHP code review to `php_reviewer`.
- Before delegating PHP test writing, check which test frameworks are installed in the project. If only PHPUnit is installed, use `test_phpunit_writer`. If only Testo is installed, use the Testo template that matches the workflow below. If both are installed or neither is installed, ask the user which framework to use before delegating.
- When using Testo, prefer TDD for new features. Start with `test_testo_writer_tdd` to write and verify a failing test for the agreed behavior. Delegate implementation to `php_engineer` and rerun the same test afterward. Use `test_testo_writer` when adding tests to existing behavior outside TDD.

## Fleet Orchestrator Delivery

- The orchestrator completes fleet work that changes the repository by opening the pull requests and reporting their links and verification status.
- Use one pull request for changes that need to be reviewed and merged together. Open separate pull requests for subtasks that can be reviewed and merged independently.

## Fleet Orchestrator Pause

- Pause the fleet when the orchestrator or any worker receives a usage notice showing 15% or less remaining in the current five-hour limit. Stop dispatching assignments and starting new checks.
- Ask active workers to save their current changes and report what is complete, verified, or pending before ending their turns. Once they have finished, clean up their Herdr terminals. Preserve their worktrees, branches, local commits, and any uncommitted changes for resumption.
- Save a checkpoint under `.codex/status/` with the worktree paths, relevant commit IDs, verification results, open blockers, and the next steps. Report the checkpoint path and outstanding work to the user and the parent terminal, if named.

## Branch and Worktree Cleanup

- After a pull request is merged, verify that its changes are in the target branch. Remove the worktrees and local and remote branches you created for that work. Preserve any unmerged changes and workspaces used for other tasks.
- After verifying that all of the task's changes are merged into `main`, remove every temporary artifact created for the task. This includes local specs and plans, checkpoints, review notes, logs and reports, patches, and empty directories created for the task. Preserve artifacts used by other tasks.
- During task cleanup, use `hc ls --all` and the recorded terminal IDs to identify terminals opened for implementation, testing, and review. Stop live task terminals with `hc kill <id>` and remove any finished task terminals that remain with `hc rm <id>`. Run `hc ls --all` again to verify the task terminals are gone. Preserve terminals used for other work.

## Working with Herdr (`hc`)

You run inside a Linux Docker container. The `hc` CLI in this container talks to a herdr-core that also runs here. The host's Herdr App shows this core as a remote machine, so every terminal you create is visible to the user there.

- Use `hc` to create and manage terminals. Consult `hc --skill` and `hc <command> --help` for the installed CLI.
- Terminals you create already live in this container, with the same network (VPN), filesystem (`/app`), user, and credentials. Do not try to reach the host, and do not use `docker`, `make`, or `ssh` to start sub-agents.
- Record the terminal ID returned by `hc run`. Check `first_message.sent` and inspect `hc get <id>` and `hc read <id>` if delivery failed. Check progress with `hc ls` and `hc wait <id>`.
- Give each sub-agent a narrow, self-contained task and its own working area. Do not let two sub-agents edit the same files at once.
- Stop terminals you no longer need.

### PHP templates

Check `hc templates` before delegation. Each local `~/.config/herdr-core/templates/<role>.md` uses YAML frontmatter with `name`, `description`, and `command`. Start the command with `codex --no-daemon -c check_for_update_on_startup=false` and append `--model <model> -c model_reasoning_effort=<effort>` for templates listed below. The startup check setting prevents the container's Codex from attempting a global npm update during startup.

When creating or refreshing a template, copy the name, description, and body (`developer_instructions`) from the installed PHP plugin's `codex/agents/<role>.toml`. Use the `test_testo_writer` role as the basis for `test_testo_writer_tdd` and preserve the TDD template's distinct name, description, and test-first workflow. The body supplies the role instructions in the first message. Assign work directly to the worker and prohibit recursive delegation.

| Template | Model | Reasoning effort | Scope |
|---|---|---|---|
| `php_engineer` | `gpt-6.2-sol` | `high` | Implement production PHP within the assigned files and contracts. |
| `test_testo_writer` | `gpt-6.2-sol` | `high` | Write and run focused Testo tests for existing behavior. |
| `test_testo_writer_tdd` | `gpt-6.2-sol` | `high` | Write and run failing Testo tests for the agreed behavior before implementation. |
| `php_reviewer` | `gpt-6.3-astra` | `medium` | Review the specified diff read-only and report findings with file and line references. |

Pass the task on launch. Expand the parent's terminal ID in the launching shell so the worker knows where to report completion or blockers. Replace the example scope with the actual assignment.

```sh
hc run --bg --rm --cwd /app --name implementation php_engineer "Implement <scope>. Report via hc send $HC_TERMINAL_ID '<result>'."
hc run --bg --rm --cwd /app --name tests test_testo_writer "Test <scope>. Report via hc send $HC_TERMINAL_ID '<result>'."
hc run --bg --rm --cwd /app --name tdd-tests test_testo_writer_tdd "Write failing Testo tests for <agreed behavior>. Report via hc send $HC_TERMINAL_ID '<result>'."
hc run --bg --rm --cwd /app --name review php_reviewer "Review <diff> read-only. Report via hc send $HC_TERMINAL_ID '<result>'."
```
