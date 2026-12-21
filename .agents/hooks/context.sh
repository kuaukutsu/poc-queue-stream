#!/bin/sh

export LC_ALL=C

root=$(git rev-parse --show-toplevel 2>/dev/null) || exit 0
cd "$root" || exit 0

head=$(git rev-parse --verify HEAD 2>/dev/null) || exit 0

branch=$(git symbolic-ref --quiet --short HEAD 2>/dev/null)
rc=$?
case $rc in
    0)
        case "$branch" in
            ''|*[!A-Za-z0-9._/-]*) branch='(omitted)' ;;
            *) [ "${#branch}" -le 80 ] || branch='(omitted)' ;;
        esac
        ;;
    1) branch='(detached)' ;;
    *) exit 0 ;;
esac

status=$(git --no-optional-locks -c core.fsmonitor=false status \
    --porcelain=v1 --untracked-files=no --ignore-submodules=all 2>/dev/null) || exit 0

tracked=clean
[ -z "$status" ] || tracked=modified

printf 'Workspace: branch=%s head=%.12s tracked=%s\n' "$branch" "$head" "$tracked"

if [ -f .agents/hooks/guide.md ]; then
    printf 'Guide: .agents/hooks/guide.md\n'
fi