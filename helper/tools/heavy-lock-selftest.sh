#!/usr/bin/env bash
# Two concurrent acquirers must serialize: their [start,end] intervals may not overlap.
set -u; cd "$(dirname "$0")"; export EDUFY_HEAVY_LOCK=$(mktemp); out=$(mktemp)
acq() { ( source lib/heavy-lock.sh; heavy_lock 2>/dev/null; echo "$1 start $(date +%s%N)" >>"$out"; sleep 1; echo "$1 end $(date +%s%N)" >>"$out" ) & }
acq a; acq b; wait
s1=$(awk '/^a start/{print $3}' "$out"); e1=$(awk '/^a end/{print $3}' "$out"); s2=$(awk '/^b start/{print $3}' "$out"); e2=$(awk '/^b end/{print $3}' "$out")
rm -f "$out" "$EDUFY_HEAVY_LOCK"
if [ "$e1" -le "$s2" ] || [ "$e2" -le "$s1" ]; then echo "heavy-lock selftest: OK (serialized)"; else echo "heavy-lock selftest: FAIL (overlap)"; exit 1; fi
