#!/bin/sh
set -eu
cd "$(dirname "$0")"
tmp=$(mktemp -d)
trap 'rm -rf "$tmp"' EXIT
git init -q "$tmp"
mkdir -p "$tmp/.agents/hooks" "$tmp/sub" "$tmp/.codex"
cp context.sh guide.md "$tmp/.agents/hooks/"
cp ../../.codex/hooks.json "$tmp/.codex/"
cd "$tmp/sub"
git add ../.agents ../.codex
git -c user.name=Test -c user.email=test@example.org commit -qm initial
run_hook() {
    command=$(jq -er --arg e "$1" '.hooks[$e][0].hooks[0].command' ../.codex/hooks.json)
    jq -n --arg e "$1" --arg p "$2" '{hook_event_name:$e,prompt:$p}' | sh -c "$command"
}
run_hook SessionStart '' | jq -e '.hookSpecificOutput.additionalContext | contains("(clean)")' >/dev/null
touch private-file
run_hook SessionStart '' | jq -e '.hookSpecificOutput.additionalContext | contains("local changes") and (contains("private-file")|not)' >/dev/null
run_hook UserPromptSubmit 'DLQ тесты PHPStan Infection PHPBench PRIVATE' |
    jq -e '.hookSpecificOutput | .hookEventName=="UserPromptSubmit" and (.additionalContext | (split("\n")|length)==5 and (contains("PRIVATE")|not))' >/dev/null
run_hook UserPromptSubmit 'Testo' | jq -e '.hookSpecificOutput.additionalContext | startswith("- Unit tests") and (contains("\n")|not)' >/dev/null
[ -z "$(run_hook UserPromptSubmit 'Update package metadata')" ]
[ "$(git status --porcelain)" = '?? sub/' ]
echo 'Hook checks passed'
