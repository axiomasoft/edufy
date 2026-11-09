#!/usr/bin/env bash
# Entrypoint contract with a fake Docker executable; not an isolated-image/release readiness smoke.
set -euo pipefail
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
temporary=$(mktemp -d)
trap 'rm -rf -- "$temporary"' EXIT
export PATH="$temporary:$PATH" CATALOG_TEST_DIR="$temporary" EDUFY_HEAVY_LOCK="$temporary/heavy.lock"
export COMPOSE_DISABLE_ENV_FILE=1 EDUFY_TOOLS_UID=0 EDUFY_TOOLS_GID=0
export EDUFY_RELEASE_NETWORK=catalog-test-network APP_KEY=disposable-test-key
export DB_HOST=pgsql DB_DATABASE=edufy_catalog_runner_test DB_USERNAME=test_only DB_PASSWORD=disposable-test-only
export FAKE_SERVICE=notifications FAKE_EXIT=0
image="sha256:$(printf 'a%.0s' {1..64})"
cat >"$temporary/docker" <<'SH'
#!/usr/bin/env bash
set -euo pipefail
if [ "$1" = image ]; then printf '%s\n' "$FAKE_SERVICE"; exit 0; fi
printf '%s\0' "$@" >"$CATALOG_TEST_DIR/argv"
exit "$FAKE_EXIT"
SH
chmod +x "$temporary/docker"
passed=0
expect_exit() {
  local expected=$1 rc=0
  shift
  "$@" >"$temporary/output" 2>&1 || rc=$?
  if [ "$rc" != "$expected" ]; then cat "$temporary/output"; echo "FAIL expected exit $expected, got $rc" >&2; exit 1; fi
  passed=$((passed + 1))
}
expect_exit 64 bash "$ROOT/tools/bin/release-catalogs" notifications edufy/notifications:latest
expect_exit 64 bash "$ROOT/tools/bin/release-catalogs" platform "$image"
expect_exit 64 env -u DB_DATABASE bash "$ROOT/tools/bin/release-catalogs" notifications "$image"
for owner in notifications platform; do
  export FAKE_SERVICE=$owner
  expect_exit 0 bash "$ROOT/tools/bin/release-catalogs" "$owner" "$image"
  python3 - "$temporary/argv" "$owner" "$image" <<'PY'
import pathlib, sys
args = pathlib.Path(sys.argv[1]).read_bytes().decode().rstrip('\0').split('\0')
owner, image = sys.argv[2:]
assert args[:5] == ['run', '--rm', '--pull=never', '--network', 'catalog-test-network'], args
assert args[-4:] == [image, 'artisan', owner + ':catalog:sync', '--no-interaction'], args
assert args[5:9] == ['--workdir', '/var/www/html', '--entrypoint', 'php'], args
assert not any(a in ['-v', '--volume', '--mount', '--env-file', '--privileged'] for a in args), args
assert 'DB_PASSWORD' in args and 'disposable-test-only' not in args, args
assert 'APP_ENV=production' in args and 'AUTORUN_ENABLED=false' in args, args
assert not any('ENFORCE' in a or 'CUTOVER' in a for a in args), args
PY
  passed=$((passed + 1))
done
export FAKE_SERVICE=notifications FAKE_EXIT=17
expect_exit 17 bash "$ROOT/tools/bin/release-catalogs" notifications "$image"
echo "catalog release entrypoint: $passed pass (fake Docker, no image/release smoke)"
