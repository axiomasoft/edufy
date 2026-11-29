#!/usr/bin/env bash
# Owner install re-run check for tools/bin/install (replaces the --fail-after fault points of the root edufy:bootstrap test
# SC-ONBOARD-001, which asserted a single cross-service rollback). Each owner step now commits on its own, so the
# contract is: a fault in a step leaves that step's data unchanged (owner transaction), keeps earlier steps,
# and a re-run resumes from the failed step and converges to exactly one admin + one school, never re-running
# completed steps and never storing the credential.
# The owner commands are replaced by stub "artisans" (EDUFY_IDENTITY_ARTISAN / EDUFY_SCHOOL_ARTISAN) that keep their
# idempotent state in files and honour --fail-after like the real commands; the DB-level rollback of each owner
# command is covered by the owner module tests once owner schemas exist (test-migration ledger).
# Usage: bash tools/tests/install-rerun.sh   (no Docker, no DB). Exit 0 = all assertions hold.
set -uo pipefail
root=$(cd "$(dirname "$0")/../.." && pwd)
work=$(mktemp -d) || { echo "install-rerun: mktemp failed" >&2; exit 2; }; trap 'rm -rf "$work"' EXIT
fail=0; pass=0
check() { if eval "$2"; then pass=$((pass+1)); else echo "FAIL: $1" >&2; fail=$((fail+1)); fi; }

cat > "$work/stub" <<'STUB'
#!/usr/bin/env bash
# stub owner command: <db-dir> <command> [options]; logs every call, persists only when no fault is injected
db=$1; shift; cmd=$1; shift; echo "$cmd" >> "$db/calls"
fault=''; for a in "$@"; do case "$a" in --fail-after=*) fault=${a#*=};; --credential-file=*) cred=${a#*=};; esac; done
case "$cmd" in
  identity:first-admin)
    [ -f "$db/admin" ] || { id=11111111-1111-4111-8111-111111111111; [ -n "$fault" ] && { echo "Injected fault after admin." >&2; exit 1; }; echo "$id" > "$db/admin"; }
    echo "admin_id=$(cat "$db/admin")" ;;
  school:onboard)
    [ -f "$db/school" ] || { id=22222222-2222-4222-8222-222222222222; [ -n "$fault" ] && { echo "Injected fault after school." >&2; exit 1; }; echo "$id" > "$db/school"; }
    echo "school_id=$(cat "$db/school")" ;;
esac
STUB
chmod +x "$work/stub"; mkdir -p "$work/db"
export EDUFY_IDENTITY_ARTISAN="$work/stub $work/db" EDUFY_SCHOOL_ARTISAN="$work/stub $work/db"
secret='s3cret-credential-value-xyz'
(umask 077; printf '%s' "$secret" > "$work/cred")
state="$work/state.env"
opts=(--admin-email=owner@example.test "--credential-file=$work/cred" --country=RU --region=RU-MOW --school-key=school-a "--state=$state")
calls() { grep -c "^$1\$" "$work/db/calls" 2>/dev/null || true; }

# 1. fault after admin: nothing persisted, no state
"$root/tools/bin/install" "${opts[@]}" --fail-after=admin >/dev/null 2>&1; e=$?
check "fault admin exits 1" "[ $e -eq 1 ]"
check "fault admin persists no admin" "[ ! -f $work/db/admin ]"
check "fault admin writes no state" "[ ! -s $state ] || ! grep -q 'admin_id=.' $state"
# 2. fault after school: admin step kept, school not created
"$root/tools/bin/install" "${opts[@]}" --fail-after=school >/dev/null 2>&1; e=$?
check "fault school exits 1" "[ $e -eq 1 ]"
check "admin kept after school fault" "[ -f $work/db/admin ] && grep -q 'admin_id=1111' $state"
check "fault school persists no school" "[ ! -f $work/db/school ]"
# 3. re-run resumes at step 2 only
before=$(calls identity:first-admin)
out=$("$root/tools/bin/install" "${opts[@]}" 2>&1); e=$?
check "resume exits 0" "[ $e -eq 0 ]"
check "resume skips completed admin step" "[ $(calls identity:first-admin) -eq $before ]"
check "school created once" "[ -f $work/db/school ] && grep -q 'school_id=2222' $state"
# 4. re-run after completion: no owner calls at all
n=$(wc -l < "$work/db/calls"); "$root/tools/bin/install" "${opts[@]}" >/dev/null 2>&1; e=$?
check "completed re-run exits 0" "[ $e -eq 0 ]"
check "completed re-run calls nothing" "[ $(wc -l < $work/db/calls) -eq $n ]"
# 5. lost state file: owner commands are idempotent, converges to the same IDs
rm -f "$state"; "$root/tools/bin/install" "${opts[@]}" >/dev/null 2>&1; e=$?
check "lost-state re-run exits 0" "[ $e -eq 0 ]"
check "lost-state converges to same IDs" "grep -q 'admin_id=1111' $state && grep -q 'school_id=2222' $state"
# 6. credential never in state or output; state is 0600
check "credential not in state" "! grep -qF '$secret' $state"
check "credential not in output" "! printf '%s' \"\$out\" | grep -qF '$secret'"
check "state mode 0600" "[ \$(stat -c %a $state) = 600 ]"
# 7. usage errors
"$root/tools/bin/install" --country=RU >/dev/null 2>&1; e=$?
check "missing options exit 64" "[ $e -eq 64 ]"
"$root/tools/bin/install" "${opts[@]}" --fail-after=other >/dev/null 2>&1; e=$?
check "bad fault point exit 64" "[ $e -eq 64 ]"

# A corrupted state must never produce a successful commissioning report.
printf 'admin_id=broken\nschool_id=broken\n' > "$state"
"$root/tools/bin/install" "${opts[@]}" >/dev/null 2>&1; e=$?
check "invalid state refuses" "[ $e -eq 1 ]"
"$root/tools/bin/install" "${opts[@]}" --restart >/dev/null 2>&1; e=$?
check "explicit replay repairs state" "[ $e -eq 0 ] && grep -q 'school_id=2222' $state"

# Two callers sharing a new state path invoke each owner once.
before=$(wc -l < "$work/db/calls")
"$root/tools/bin/install" "${opts[@]}" "--state=$work/concurrent.env" >/dev/null 2>&1 & first=$!
"$root/tools/bin/install" "${opts[@]}" "--state=$work/concurrent.env" >/dev/null 2>&1 & second=$!
wait "$first"; a=$?; wait "$second"; b=$?
check "parallel runs complete" "[ $a -eq 0 ] && [ $b -eq 0 ]"
check "parallel runs invoke each owner once" "[ $(wc -l < "$work/db/calls") -eq $((before+2)) ]"

echo "install-rerun: $pass passed, $fail failed"
[ $fail -eq 0 ]
