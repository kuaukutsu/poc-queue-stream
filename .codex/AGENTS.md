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

- Use `hc` to create and manage terminals, and follow the `herdr` skill for exact syntax. If the skill and this note disagree, trust `hc --help` and the skill.
- Terminals you create already live in this container, with the same network (VPN), filesystem (`/app`), user, and credentials. Do not try to reach the host, and do not use `docker`, `make`, or `ssh` to start sub-agents.
- To start a sub-agent, run it directly in a new terminal, for example `hc run --bg --cwd /app codex "<task>"`. Record the terminal ID that `hc` returns.
- When you delegate a task, tell the sub-agent in its prompt to report back with `hc send <your-terminal-id> "<result>"`, then check progress with `hc ls` and read the terminal's output instead of polling blindly.
- Give each sub-agent a narrow, self-contained task and its own working area. Do not let two sub-agents edit the same files at once.
- Stop terminals you no longer need.
