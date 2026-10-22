#!/usr/bin/env bash
# Cheap gate before EVERY commit (rule, STRATEGY §4): workspace check + pint + contracts compat (ci-local steps).
# Usage: helper/tools/precommit.sh   → exit 1 if any FAIL.
set -u
cd "$(dirname "$0")/../.."
php tools/bin/workspace manifest --write >/dev/null 2>&1
out=$(CI_ONLY='^(workspace/check|quality/pint|contracts/compat)$' helper/tools/ci-local.sh static 2>&1)
echo "$out" | grep '^CI '
! echo "$out" | grep -q '^CI .*: FAIL'
