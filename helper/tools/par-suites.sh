#!/usr/bin/env bash
# Parallel suites: one lane per service (modules of one service share apps/<svc>/vendor -> sequential inside a lane),
# lanes run concurrently (each suite has its own compose project and pgsql). Usage:
#   helper/tools/par-suites.sh <log-prefix> svc:Module:suite[:filter] ...   (EDUFY_PAR_LANES, default 2)
set -u
cd "$(dirname "$0")/../.."
prefix=$1; shift
export COMPOSER_DISABLE_ENV_FILE=1 EDUFY_TOOLS_UID=$(id -u) EDUFY_TOOLS_GID=$(id -g)
mkdir -p storage/helper-logs
declare -A lane
for x in "$@"; do s=${x%%:*}; lane[$s]+="$x "; done
run_lane() {
  for x in $1; do
    IFS=: read -r s m su f <<<"$x"; log="storage/helper-logs/$prefix-$m-$su.log"
    tools/bin/suite "$s" "$m" "$su" ${f:+--filter=$f} >"$log" 2>&1; rc=$?
    echo "RESULT $s $m $su rc=$rc $(grep -E '^test module' "$log" | tail -1)"
  done
}
export -f run_lane; export prefix
printf '%s\n' "${lane[@]}" | xargs -P "${EDUFY_PAR_LANES:-2}" -I{} bash -c 'run_lane "{}"'
echo PAR_DONE
