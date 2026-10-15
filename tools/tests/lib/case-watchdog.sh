# shellcheck shell=bash
# Per-case watchdog for the negatives suites (C4.1): a case that runs longer than NEG_CASE_TIMEOUT seconds (default
# 120) without reaching its PASS/FAIL line ends the suite with "TIMEOUT" naming the last finished case, so a hang is
# located instead of eating the gate's 1800 s step limit. Call case_beat "<name>" after every case result.
NEG_CASE_TIMEOUT="${NEG_CASE_TIMEOUT:-120}"
_neg_beat="$(mktemp)"
echo "(suite start)" >"$_neg_beat"
case_beat() { printf '%s\n' "$1" >"$_neg_beat"; }
(
  suite=$$
  while kill -0 "$suite" 2>/dev/null; do
    sleep 5
    age=$(( $(date +%s) - $(stat -c %Y "$_neg_beat" 2>/dev/null || date +%s) ))
    if [ "$age" -gt "$NEG_CASE_TIMEOUT" ]; then
      echo "TIMEOUT: no case finished for ${age}s (limit ${NEG_CASE_TIMEOUT}s); the case after '$(cat "$_neg_beat")' hangs" >&2
      kids=$(pgrep -P "$suite" 2>/dev/null)
      kill -KILL "$suite" 2>/dev/null
      [ -z "$kids" ] || kill -KILL $kids 2>/dev/null
      exit 0
    fi
  done
  rm -f "$_neg_beat"
) &
disown
