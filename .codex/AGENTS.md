# Repository Guidelines

## Project Overview

- `kuaukutsu/poc-queue-stream` is a PHP 8.3+ library for publishing and consuming tasks through Redis Streams. It supports Redis and Valkey and uses `amphp/redis` and `kuaukutsu/queue-core`.
- Start with `src/Builder.php`, `src/Publisher.php`, and `src/Consumer.php` for the library entry points. Stream operations and consumer workflows live in `src/internal/`.
- Consult the push and consume sections of `README.md` when changing payload storage, acknowledgements, retries, or dead-letter handling.

## Documentation

- Keep feature specs and implementation plans local under `.codex/`. Use `.codex/superpowers/specs/` and `.codex/superpowers/plans/` for Superpowers documents. These are working documents for implementation. After release, the code is the source of truth for feature behavior.
- Record lasting decisions and principles in ADRs, PDRs, or DDRs. Store these records in the tracked `docs/` directory.

## Development and Verification

- Install development dependencies with `composer install`. Run `composer check` for PHP_CodeSniffer, Psalm, and PHPStan. CI runs those checks on PHP 8.3 and 8.4.
- PHPUnit 10 is the declared test framework. `tests/simulation/` contains runnable queue examples, and `tests/stub/` contains their fixtures. Run new PHPUnit test files with `vendor/bin/phpunit <path>`.
- Queue simulations and PHPBench benchmarks use the Redis and Valkey services in `docker-compose.yml`. See `README.md` and `make help` for the available commands.

## Security & Configuration

Do not commit credentials or populated local environment files. Keep secrets in the documented local env files and provide only placeholder values in examples. Avoid weakening VPN checks or exposing credentials in image build output.

## Communication Guidelines

- write all code and code comments in English
- communicate with the user in Russian

## PHP Subagents

- Delegate PHP implementation to `php_engineer`.
- Delegate PHP code review to `php_reviewer`.
- Before delegating PHP test writing, check which test frameworks are installed in the project. If only PHPUnit is installed, use `test_phpunit_writer`. If only Testo is installed, use `test_testo_writer`. If both are installed or neither is installed, ask the user which framework to use before delegating.

## Working with Herdr (`hc`)

You run inside a Linux Docker container. The `hc` CLI in this container talks to a herdr-core that also runs here. The host's Herdr App shows this core as a remote machine, so every terminal you create is visible to the user there.

- Use `hc` to create and manage terminals. Consult `hc --skill` and `hc <command> --help` for the installed CLI.
- Terminals you create already live in this container, with the same network (VPN), filesystem (`/app`), user, and credentials. Do not try to reach the host, and do not use `docker`, `make`, or `ssh` to start sub-agents.
- Record the terminal ID returned by `hc run`. Check `first_message.sent` and inspect `hc get <id>` and `hc read <id>` if delivery failed. Check progress with `hc ls` and `hc wait <id>`.
- Give each sub-agent a narrow, self-contained task and its own working area. Do not let two sub-agents edit the same files at once.
- Stop terminals you no longer need.

### PHP templates

Check `hc templates` before delegation. Each local `~/.config/herdr-core/templates/<role>.md` uses YAML frontmatter with `name`, `description`, and `command: codex --no-daemon -c check_for_update_on_startup=false`. The flag prevents the container's Codex from attempting a global npm update during startup. Copy the name, description and body (`developer_instructions`) from the installed PHP plugin's `codex/agents/<role>.toml` when creating or refreshing a template. The body supplies the role instructions in the first message. Assign work directly to the worker and prohibit recursive delegation.

| Template | Scope |
|---|---|
| `php_engineer` | Implement production PHP within the assigned files and contracts. |
| `test_testo_writer` | Write and run focused Testo tests for the assigned behavior. |
| `php_reviewer` | Review the specified diff read-only and report findings with file and line references. |

Pass the task on launch. Expand the parent's terminal ID in the launching shell so the worker knows where to report completion or blockers. Replace the example scope with the actual assignment.

```sh
hc run --bg --rm --cwd /app --name implementation php_engineer "Implement <scope>. Report via hc send $HC_TERMINAL_ID '<result>'."
hc run --bg --rm --cwd /app --name tests test_testo_writer "Test <scope>. Report via hc send $HC_TERMINAL_ID '<result>'."
hc run --bg --rm --cwd /app --name review php_reviewer "Review <diff> read-only. Report via hc send $HC_TERMINAL_ID '<result>'."
```
