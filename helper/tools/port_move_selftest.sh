#!/usr/bin/env bash
# Regression guard for port_move.py (2.2 incident): the pre-fix removal rule must trip the post-condition
# and leave the contract untouched. Run from repo root after editing port_move.py.
set -euo pipefail
buggy=$(mktemp --suffix=.py)
trap 'rm -f "$buggy"' EXIT
sed "s/    if o\['id'\] in CONSOLIDATED:/    if o['id'] == new_op:/" helper/tools/port_move.py > "$buggy"
if python3 "$buggy" commerce Marketplace identity.global_grants.holders PlatformModerationReader actorIdsForClubVetting X 2>/dev/null; then
  echo "FAIL: buggy removal was not caught"; exit 1
fi
git diff --quiet -- contracts apps || { echo "FAIL: contract modified by a failed move"; exit 1; }
echo "PASS: port_move guard catches lost consolidated consumers"
