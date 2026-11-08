#!/usr/bin/env bash
# Small real-files regression for the shared fixture copier. No vendor, Docker or database needed.
set -euo pipefail
REPO="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
# Executable PATH mocks must work when Docker mounts /tmp with noexec.
mkdir -p "$REPO/storage/hybrid"
TEST_TMP="$(mktemp -d "$REPO/storage/hybrid/workspace-copy.XXXXXX")"
trap 'rm -rf "$TEST_TMP"' EXIT
ROOT="$TEST_TMP/source"; TMP="$TEST_TMP/run"
EXPECTED="$TEST_TMP/expected"
mkdir -p "$ROOT" "$TMP" "$EXPECTED"
source "$REPO/tools/tests/lib/workspace-copy.sh"
pass=0
ok() { pass=$((pass+1)); printf 'PASS %s\n' "$1"; }
put() {
  local path=$1 selected=$2
  mkdir -p "$ROOT/$(dirname "$path")"
  printf '%s\n' "$path" > "$ROOT/$path"
  if [[ "$selected" = yes ]]; then
    mkdir -p "$EXPECTED/$(dirname "$path")"
    cp "$ROOT/$path" "$EXPECTED/$path"
  fi
}
inventory() {
  php -r '
    $root=$argv[1]; $result=[];
    $files=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST);
    foreach ($files as $file) {
      $path=substr($file->getPathname(), strlen($root)+1);
      $result[$path]=$file->isLink() ? "link:".readlink($file->getPathname()) : ($file->isDir() ? "dir" : hash_file("sha256", $file->getPathname()));
    }
    ksort($result, SORT_STRING); echo json_encode($result, JSON_THROW_ON_ERROR);
  ' "$1"
}
for path in apps/school/{composer.json,composer.lock,service.json,bootstrap/catalog/modules.json} \
  'apps/school/resources/a space.txt' apps/school/storage/logs/.gitignore \
  apps/school/node_modules/nested/.gitignore apps/school/bootstrap/cache/.gitignore \
  modules/school/Journal/composer.json modules/school/Journal/database/migrations/one.php \
  modules/school/Journal/src/Example.php modules/school/Journal/tests/Example.php \
  modules/school/Journal/routes/web.php modules/school/Journal/CONTEXT.md \
  modules/platform/Platform/config/settings.php \
  packages/{kernel,runtime,testing}/src/Example.php packages/kernel/composer.json \
  architecture/manifests/{private-packages,profiles,modules,capabilities,data-ownership,unavailable-capabilities}.json \
  architecture/schemas/{service,unavailable-capabilities}.schema.json architecture/generated/modules/Journal.json \
  contracts/example/schema.json .private/package/packages/core/composer.json \
  .private/agentools-platform/packages/agentools-core/composer.json \
  .private/agentools-platform/php/composer.json .private/vaulter/packages/media/composer.json \
  '.private/a space/packages/a package/composer.json' compose.yaml tools/bin/workspace; do
  put "$path" yes
done
for path in apps/school/vendor/package/.gitignore apps/school/vendor/package/src/Skip.php \
  apps/school/node_modules/nested/index.js apps/school/storage/logs/runtime.log \
  apps/school/bootstrap/cache/config.php modules/school/Journal/vendor/package/Skip.php \
  modules/school/Journal/README.md .private/package/vendor/Unused.php \
  .private/package/composer.json .private/package/php/src/Unused.php \
  .private/package/packages/core/src/Unused.php; do
  put "$path" no
done
mkdir -p "$ROOT/architecture/generated/empty" "$EXPECTED/architecture/generated/empty"
before=$(inventory "$ROOT")
expected=$(inventory "$EXPECTED")
d=$(workspace_copy)
[[ -n "$d" && -d "$d" && $(inventory "$d") = "$expected" ]]
ok 'complete selected path/content inventory, placeholders, spaces and empty directories'
[[ $(inventory "$ROOT") = "$before" ]]
ok 'copy leaves complete source inventory unchanged'
# Overwrite an inode in place, remove a file and add a new file: hardlinks and stale copies would fail.
printf 'mutated\n' > "$d/modules/school/Journal/src/Example.php"
printf 'mutated D20 registry\n' > "$d/architecture/manifests/unavailable-capabilities.json"
rm "$d/architecture/schemas/unavailable-capabilities.schema.json"
rm "$d/apps/school/service.json"
printf 'extra\n' > "$d/case-only"
d=$(workspace_copy)
[[ $(inventory "$d") = "$expected" && $(inventory "$ROOT") = "$before" ]]
ok 'case mutation cannot contaminate seed, next case or source'

# Optional input is absent above and included in a separate invocation when present.
put architecture/manifests/version-exceptions.json yes
before=$(inventory "$ROOT")
TMP="$TEST_TMP/optional"; mkdir -p "$TMP"
d=$(workspace_copy)
[[ $(inventory "$d") = "$(inventory "$EXPECTED")" ]]
ok 'optional version exceptions are preserved when present'

must_fail() {
  local name=$1 rc=0 output
  output=$(workspace_copy) || rc=$?
  [[ "$rc" != 0 && -z "$output" && ! -e "$TMP/ws" ]]
  ok "$name fails closed without a successful or partial fixture"
}
TMP="$TEST_TMP/missing"; mkdir -p "$TMP"
mv "$ROOT/compose.yaml" "$TEST_TMP/compose.yaml"
must_fail 'missing required input'
mv "$TEST_TMP/compose.yaml" "$ROOT/compose.yaml"

mkdir -p "$TEST_TMP/mock"
REAL_FIND=$(command -v find); REAL_CP=$(command -v cp)
export REAL_FIND REAL_CP
cat > "$TEST_TMP/mock/find" <<'MOCK'
#!/usr/bin/env bash
[[ "${FAIL_FIND:-0}" != 1 ]] || exit 42
exec "$REAL_FIND" "$@"
MOCK
cat > "$TEST_TMP/mock/cp" <<'MOCK'
#!/usr/bin/env bash
if [[ "${FAIL_COPY:-}" = all || ( "${FAIL_COPY:-}" = clone && "$1" = -a ) ]]; then
  exit 43
fi
exec "$REAL_CP" "$@"
MOCK
chmod +x "$TEST_TMP/mock/"*
export PATH="$TEST_TMP/mock:$PATH"
TMP="$TEST_TMP/discovery-failure"; mkdir -p "$TMP"
export FAIL_FIND=1
must_fail 'discovery error'
unset FAIL_FIND
TMP="$TEST_TMP/copy-failure"; mkdir -p "$TMP"
export FAIL_COPY=all
must_fail 'seed copy error'
unset FAIL_COPY
TMP="$TEST_TMP/clone-failure"; mkdir -p "$TMP"
d=$(workspace_copy)
export FAIL_COPY=clone
must_fail 'case copy error'
unset FAIL_COPY
[[ $(inventory "$ROOT") = "$before" ]]
ok 'excluded source files remain intact after failure cases'
printf 'workspace copy: %s pass\n' "$pass"
