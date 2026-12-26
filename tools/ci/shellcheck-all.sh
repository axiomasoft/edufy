#!/usr/bin/env bash
set -euo pipefail

if ! command -v shellcheck >/dev/null 2>&1; then
    echo "shellcheck-all: shellcheck not installed; skipping local advisory check" >&2
    exit 0
fi

mapfile -t scripts < <(git ls-files 'tools/ci/*.sh' 'tools/tests/*.sh' 'tools/bin/*.sh' 'scripts/*.sh')
if [ "${#scripts[@]}" -eq 0 ]; then
    echo "shellcheck-all: no scripts found"
    exit 0
fi

shellcheck -S error -e SC1091 "${scripts[@]}"
echo "shellcheck-all: OK (${#scripts[@]} scripts)"
