#!/usr/bin/env bash
# Negative checks for tools/bin/fetch-private (P0). Runs in a throw-away copy; never
# touches the real .private/. Online case runs only when AZGUARD_TOKEN is set.
#   bash tools/tests/fetch-private-negatives.sh
set -uo pipefail
root="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
tmp="$(mktemp -d)"; trap 'rm -rf "$tmp"' EXIT
mkdir -p "$tmp/tools/bin" "$tmp/architecture/manifests"
cp "$root/tools/bin/fetch-private" "$tmp/tools/bin/"
manifest="$tmp/architecture/manifests/private-packages.json"
cp "$root/architecture/manifests/private-packages.json" "$manifest"
pass=0; fail=0
expect() { # name expected_exit expected_text command...
  local name="$1" want="$2" text="$3"; shift 3
  out="$("$@" 2>&1)"; code=$?
  if [[ "$code" == "$want" && "$out" == *"$text"* ]]; then pass=$((pass+1)); echo "PASS $name (exit $code)";
  else fail=$((fail+1)); echo "FAIL $name (exit $code, want $want): ${out:0:300}"; fi
}
fp() { env -u AZGUARD_TOKEN -u CHATOM_TOKEN php "$tmp/tools/bin/fetch-private" "$@"; }

expect no-token 2 "missing token env: AZGUARD_TOKEN" fp
[[ ! -e "$tmp/.private" ]] && { pass=$((pass+1)); echo "PASS no-token-nothing-created"; } || { fail=$((fail+1)); echo "FAIL no-token created .private"; }
expect partial-token 2 "CHATOM_TOKEN" env -u CHATOM_TOKEN AZGUARD_TOKEN=x php "$tmp/tools/bin/fetch-private"
expect empty-private-check 1 "missing or empty" fp --check
mkdir -p "$tmp/.private"
expect empty-dir-check 1 "missing or empty" fp --check
expect unknown-only 64 "unknown repository id" fp --only=nope
python3 - "$manifest" <<'PY'
import json,sys; p=sys.argv[1]; d=json.load(open(p)); d['repositories'][0]['commit']='deadbeef'; json.dump(d,open(p,'w'))
PY
expect short-commit 64 "full 40-hex SHA" fp --check
if [[ -d "$root/.private/azguard-private/.git" ]]; then
  cp "$root/architecture/manifests/private-packages.json" "$manifest"
  cp -r "$root/.private/azguard-private" "$tmp/.private/"
  python3 - "$manifest" <<'PY'
import json,sys; p=sys.argv[1]; d=json.load(open(p)); d['repositories'][0]['commit']='0'*40; json.dump(d,open(p,'w'))
PY
  expect wrong-commit-check 1 "!= pinned" fp --check --only=azguard-private
fi
if [[ -n "${AZGUARD_TOKEN:-}" ]]; then
  rm -rf "$tmp/.private"; cp "$root/architecture/manifests/private-packages.json" "$manifest"
  python3 - "$manifest" <<'PY'
import json,sys; p=sys.argv[1]; d=json.load(open(p)); d['repositories'][0]['commit']='0123456789abcdef0123456789abcdef01234567'; json.dump(d,open(p,'w'))
PY
  expect wrong-commit-fetch 1 "failed (exit 128)" php "$tmp/tools/bin/fetch-private" --only=azguard-private
  [[ ! -d "$tmp/.private/azguard-private" ]] && { pass=$((pass+1)); echo "PASS wrong-commit-no-checkout"; } || { fail=$((fail+1)); echo "FAIL wrong-commit left checkout"; }
  cp "$root/architecture/manifests/private-packages.json" "$manifest"
  expect bad-token 1 "failed (exit 128)" env AZGUARD_TOKEN=invalid-token php "$tmp/tools/bin/fetch-private" --only=azguard-private
else
  echo "NOT_RUN online negatives (AZGUARD_TOKEN unset)"
fi
echo "negatives: pass=$pass fail=$fail"
[[ $fail -eq 0 ]]
