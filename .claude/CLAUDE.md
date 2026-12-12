# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

## Communication Guidelines

- write all code and code comments in English
- communicate with the user in Russian

## Working with Herdr (`hc`)

You run inside a Linux Docker container. The `hc` CLI in this container talks to a herdr-core that also runs here. The host's Herdr App shows this core as a remote machine, so every terminal you create is visible to the user there.

- Use `hc` to create and manage terminals, and follow the `herdr` skill for exact syntax. If the skill and this note disagree, trust `hc --help` and the skill.
- Terminals you create already live in this container, with the same network (VPN), filesystem (`/app`), user, and credentials. Do not try to reach the host, and do not use `docker`, `make`, or `ssh` to start sub-agents.
- To start a sub-agent, run it directly in a new terminal, for example `hc run --bg --cwd /app codex "<task>"`. Record the terminal ID that `hc` returns.
- When you delegate a task, tell the sub-agent in its prompt to report back with `hc send <your-terminal-id> "<result>"`, then check progress with `hc ls` and read the terminal's output instead of polling blindly.
- Give each sub-agent a narrow, self-contained task and its own working area. Do not let two sub-agents edit the same files at once.
- Stop terminals you no longer need.