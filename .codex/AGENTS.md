# Repository Guidelines

## Project Overview

- `kuaukutsu/poc-queue-stream` is a PHP 8.3+ library for publishing and consuming tasks through Redis Streams. It supports Redis and Valkey and uses `amphp/redis` and `kuaukutsu/queue-core`.
- Start with `src/Builder.php`, `src/Publisher.php`, and `src/Consumer.php` for the library entry points. Stream operations and consumer workflows live in `src/internal/`.

## Documentation

- Keep feature specs and implementation plans local under `.codex/`. Use `.codex/superpowers/specs/` and `.codex/superpowers/plans/` for Superpowers documents. These are working documents for implementation. After release, the code is the source of truth for feature behavior.
- Record lasting decisions and principles in ADRs, PDRs, or DDRs. Store these records in the tracked `docs/` directory.

## Security & Configuration

Do not commit credentials or populated local environment files. Keep secrets in the documented local env files and provide only placeholder values in examples. Avoid weakening VPN checks or exposing credentials in image build output.

## Communication Guidelines

- write all code and code comments in English
- communicate with the user in Russian

## GitHub CLI

- Use `gh` for GitHub and pull request operations. The container entrypoint exports `GH_TOKEN` from `/run/secrets/agent.env` to the process started by `docker run` and calls `gh auth setup-git` to configure the Git credential helper.
- The Herdr bridge in `.codex/herdr.mk` launches through `docker exec`, which starts with the container's configured environment. Use an inherited `GH_TOKEN` when available. Otherwise read only that entry from `/run/secrets/agent.env` and pass it to the command environment. Verify access with `gh repo view` before starting an interactive login.
- Keep the token in the command environment and out of logs, command arguments, and repository files. Use the same environment with `gh auth git-credential` for HTTPS Git authentication. If `origin` uses SSH, set an HTTPS push URL for the Git invocation with `git -c remote.origin.pushurl=https://github.com/OWNER/REPO.git push -u origin HEAD`.

## Fleet

- Use Herdr (`hc`) for fleet subagents. Check the templates on the execution machine before dispatch.
- You run inside a Linux Docker container. Its herdr-core appears in the host's Herdr App as a remote machine, so every terminal you create is visible to the user there.
