#!/usr/bin/env bash
# Negative checks for tools/bin/fetch-private (P0). Runs in a throw-away copy; never
# touches the real .private/. Online cases run only with FETCH_PRIVATE_ONLINE=1
# (azguard-private is public: anonymous fetch, AZGUARD_TOKEN optional).
#   bash tools/tests/fetch-private-negatives.sh
set -euo pipefail
unset EDUFY_PRIVATE_LOCAL_ROOT EDUFY_PRIVATE_OFFLINE EDUFY_PRIVATE_ALLOW_REMOTE_FALLBACK EDUFY_PRIVATE_REQUIRE_CLEAN_SOURCE
root="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
tmp="$(mktemp -d)"; trap 'rm -rf "$tmp"' EXIT
mkdir -p "$tmp/tools/bin" "$tmp/architecture/manifests"
cp "$root/tools/bin/fetch-private" "$tmp/tools/bin/"
manifest="$tmp/architecture/manifests/private-packages.json"
copy_manifest() {
  python3 - "$root/architecture/manifests/private-packages.json" "$manifest" <<'PY'
import json, sys
d = json.load(open(sys.argv[1]))
for r in d["repositories"]:
    if r["id"] == "chatom":
        r["public"] = False
json.dump(d, open(sys.argv[2], "w"))
PY
}
copy_manifest
php_bin="${FETCH_PRIVATE_PHP:-php}"
pass=0; fail=0
expect() { # name expected_exit expected_text command...
  local name="$1" want="$2" text="$3"; shift 3
  code=0; out="$("$@" 2>&1)" || code=$?
  if [[ "$code" == "$want" && "$out" == *"$text"* ]]; then pass=$((pass+1)); echo "PASS $name (exit $code)";
  else fail=$((fail+1)); echo "FAIL $name (exit $code, want $want): ${out:0:300}"; fi
}
fp() { env -u AZGUARD_TOKEN -u CHATOM_TOKEN "${php_bin}" "$tmp/tools/bin/fetch-private" "$@"; }

expect no-token 2 "missing token env: CHATOM_TOKEN" fp
fp >/dev/null 2>&1 || :; [[ ! -e "$tmp/.private" ]] && { pass=$((pass+1)); echo "PASS no-token-nothing-created"; } || { fail=$((fail+1)); echo "FAIL no-token created .private"; }
expect partial-token 2 "CHATOM_TOKEN" env -u CHATOM_TOKEN AZGUARD_TOKEN=x "${php_bin}" "$tmp/tools/bin/fetch-private"
expect check-bump-exclusive 64 "exclusive" fp --check --bump
expect empty-private-check 1 "missing or empty" fp --check
mkdir -p "$tmp/.private"
expect empty-dir-check 1 "missing or empty" fp --check
expect unknown-only 64 "unknown repository id" fp --only=nope
python3 - "$manifest" <<'PY'
import json,sys; p=sys.argv[1]; d=json.load(open(p)); d['repositories'][0]['commit']='deadbeef'; json.dump(d,open(p,'w'))
PY
expect short-commit 64 "full 40-hex SHA" fp --check
if [[ -d "$root/.private/azguard-private/.git" ]]; then
  copy_manifest
  cp -r "$root/.private/azguard-private" "$tmp/.private/"
  python3 - "$manifest" <<'PY'
import json,sys; p=sys.argv[1]; d=json.load(open(p)); d['repositories'][0]['commit']='0'*40; json.dump(d,open(p,'w'))
PY
  expect wrong-commit-check 1 "!= pinned" fp --check --only=azguard-private
fi
if [[ "${FETCH_PRIVATE_ONLINE:-}" == 1 ]]; then
  rm -rf "$tmp/.private"; copy_manifest
  python3 - "$manifest" <<'PY'
import json,sys; p=sys.argv[1]; d=json.load(open(p)); d['repositories'][0]['commit']='0123456789abcdef0123456789abcdef01234567'; json.dump(d,open(p,'w'))
PY
  expect wrong-commit-fetch 1 "failed (exit 128)" env -u AZGUARD_TOKEN "${php_bin}" "$tmp/tools/bin/fetch-private" --only=azguard-private
  [[ ! -d "$tmp/.private/azguard-private" ]] && { pass=$((pass+1)); echo "PASS wrong-commit-no-checkout"; } || { fail=$((fail+1)); echo "FAIL wrong-commit left checkout"; }
  copy_manifest
  expect bad-token 1 "failed (exit 128)" env CHATOM_TOKEN=invalid-token "${php_bin}" "$tmp/tools/bin/fetch-private" --only=chatom
  expect anonymous-public 0 "FETCHED azguard-private" env -u AZGUARD_TOKEN "${php_bin}" "$tmp/tools/bin/fetch-private" --only=azguard-private
else
  echo "NOT_RUN online negatives (FETCH_PRIVATE_ONLINE!=1)"
fi
# A tiny remote and a mirror with two different revisions of the same package.
export GIT_CONFIG_GLOBAL=/dev/null GIT_CONFIG_NOSYSTEM=1
export GIT_AUTHOR_NAME=Fixture GIT_COMMITTER_NAME=Fixture
export GIT_AUTHOR_EMAIL=fixture@localhost GIT_COMMITTER_EMAIL=fixture@localhost
export EDUFY_PRIVATE_LOCAL_ROOT="$tmp/mirrors"
source_dir="$EDUFY_PRIVATE_LOCAL_ROOT/source"
mkdir -p "$source_dir/packages/core"
git init -q "$source_dir"
echo '{"name":"fixture/core"}' > "$source_dir/packages/core/composer.json"
git -C "$source_dir" add .
pin=$(git -C "$source_dir" commit-tree "$(git -C "$source_dir" write-tree)" -m pin)
git -C "$source_dir" reset -q --hard "$pin"
git clone -q --bare "$source_dir" "$tmp/remote.git"
later=$(git -C "$source_dir" commit-tree "$(git -C "$source_dir" write-tree)" -p "$pin" -m later)
git -C "$source_dir" reset -q --hard "$later"
write_manifest() {
  jq -n --arg commit "$1" --arg local_dir "${2:-source}" --arg subdir "${3:-packages/core}" \
    --arg name "${4:-fixture/core}" --arg url "$tmp/remote.git" \
    '{repositories:[{id:"fixture",local_dir:$local_dir,commit:$commit,url:$url,token_env:"FIXTURE_TOKEN",
      public:true,packages:[{name:$name,subdir:$subdir}]}]}' > "$manifest"
}
write_manifest "$pin"
mkdir -p "$tmp/.private/fixture"
touch "$tmp/.private/fixture/operator-file"
expect protect-non-checkout 1 "refusing to replace non-checkout" fp
expect preserve-non-checkout 0 "" test -f "$tmp/.private/fixture/operator-file"
mv "$tmp/.private/fixture" "$tmp/non-checkout"
echo dirty > "$source_dir/packages/core/composer.json"
expect dirty-source-strict 1 "dirty" fp --strict-clean-source
expect dirty-source-env 1 "dirty" env EDUFY_PRIVATE_REQUIRE_CLEAN_SOURCE=1 "${php_bin}" "$tmp/tools/bin/fetch-private"
expect different-head-dirty-source 0 "FETCHED fixture $pin" fp
expect clean-pinned-result 0 "OK fixture $pin" fp --check
touch "$tmp/.private/fixture/extra"
expect dirty-result-untracked 1 "working tree modified" fp --check
expect dirty-result-preserved 1 "working tree modified" fp
rm "$tmp/.private/fixture/extra"
echo modified > "$tmp/.private/fixture/packages/core/composer.json"
expect dirty-result-tracked 1 "working tree modified" fp --check
git -C "$tmp/.private/fixture" restore .
git -C "$source_dir" restore .
write_manifest "$later"
expect replace-existing-checkout 0 "FETCHED fixture $later" fp
write_manifest "$pin" source packages/packman
expect wrong-subdir 1 "expected fixture/core" fp --check
write_manifest "$pin" source packages/core fixture/wrong
expect wrong-name 1 "expected fixture/wrong" fp
expect failed-fetch-preserves-previous 0 "$later" git -C "$tmp/.private/fixture" rev-parse HEAD
ln -s "$tmp/remote.git" "$EDUFY_PRIVATE_LOCAL_ROOT/escape"
mkdir "$tmp/spy"
echo -e '#!/bin/sh\ntouch "$GIT_SPY"\nexit 99' > "$tmp/spy/git"
chmod +x "$tmp/spy/git"
for escape in escape ../remote.git; do
  write_manifest "$pin" "$escape"
  expect "escape $escape" 1 "local mirror escapes root" env GIT_SPY="$tmp/git-called" PATH="$tmp/spy:$PATH" "${php_bin}" "$tmp/tools/bin/fetch-private"
done
expect escape-before-git 0 "" test ! -e "$tmp/git-called"

# The remote has the pin, the replacement mirror only has an unrelated empty repository.
mv "$source_dir" "$tmp/original-source"
git init -q "$source_dir"
write_manifest "$pin"
expect missing-object-no-fallback 1 "missing from local mirror" fp
expect offline-overrides-fallback 1 "missing from local mirror" env EDUFY_PRIVATE_ALLOW_REMOTE_FALLBACK=1 EDUFY_PRIVATE_OFFLINE=1 "${php_bin}" "$tmp/tools/bin/fetch-private"
expect explicit-remote-fallback 0 "FETCHED fixture $pin" env EDUFY_PRIVATE_ALLOW_REMOTE_FALLBACK=1 "${php_bin}" "$tmp/tools/bin/fetch-private"
echo "negatives: pass=$pass fail=$fail"
[[ $fail -eq 0 ]]
