#!/bin/sh
set -eu
command -v jq >/dev/null || exit 0
root=$(git rev-parse --show-toplevel) || exit 0
cd "$root"
# Keep prompt text on stdin. Only emit fixed guide lines or Git metadata.
selection=$(jq -r '
  if .hook_event_name == "SessionStart" then "git"
  elif .hook_event_name == "UserPromptSubmit" then
    (.prompt // "") |
    (if test("dlq|dead.letter|retr(y|ies)|payload|acknowledg|\\back\\b|повторн|очеред"; "i") then "Queue changes" else empty end),
    (if test("testo|unit tests?|тест|tdd"; "i") then "Unit tests" else empty end),
    (if test("phpstan|psalm|phpcs|composer check|статическ"; "i") then "Static analysis" else empty end),
    (if test("infection|mutat|мутац"; "i") then "Mutation tests" else empty end),
    (if test("bench|simulat|симуляц|бенч"; "i") then "Simulations" else empty end)
  else empty end')
case "$selection" in
  '') exit 0 ;;
  git)
    ref=$(git symbolic-ref --short -q HEAD || git rev-parse --short HEAD)
    changes=$(git --no-optional-locks status --porcelain --untracked-files=normal)
    state=clean
    [ -z "$changes" ] || state='has local changes'
    event=SessionStart
    context="Current Git checkout: $ref ($state)."
    ;;
  *)
    event=UserPromptSubmit
    context=$(grep -F -f - .agents/hooks/guide.md <<END
$selection
END
)
    ;;
esac
jq -n --arg event "$event" --arg context "$context" \
  '{hookSpecificOutput:{hookEventName:$event,additionalContext:$context}}'
