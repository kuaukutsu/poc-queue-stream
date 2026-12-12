# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

## Communication Guidelines

- write all code and code comments in English
- communicate with the user in Russian

## Working with Herdr (`hc`)

You run inside a Linux Docker container. The `hc` CLI in this container talks to a herdr-core that also runs here. The host's Herdr App shows this core as a remote machine, so every terminal you create is visible to the user there.

- Use `hc` to create and manage terminals. Consult `hc --skill` and `hc <command> --help` for the installed CLI.
- Terminals you create already live in this container, with the same network (VPN), filesystem (`/app`), user, and credentials. Do not try to reach the host, and do not use `docker`, `make`, or `ssh` to start sub-agents.
- Record the terminal ID returned by `hc run`. Check `first_message.sent` and inspect `hc get <id>` and `hc read <id>` if delivery failed. Check progress with `hc ls` and `hc wait <id>`.
- Give each sub-agent a narrow, self-contained task and its own working area. Do not let two sub-agents edit the same files at once.
- Stop terminals you no longer need.