#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "${BASH_SOURCE[0]}")/../.."
php_bin="${EDUFY_PHP_BINARY:-php}"
tmp="$(mktemp -d)"
trap 'rm -rf "$tmp"' EXIT
init=docker/php/init-storage.php
marker=.edufy-storage-schema-version
lock=.edufy-storage-init.lock
dirs=(app app/private app/public framework framework/cache framework/cache/data
      framework/sessions framework/testing framework/views logs)

check_storage() {
  local root="$1" dir
  for dir in "${dirs[@]}"; do test -d "$root/$dir"; done
  test -f "$root/$lock"
  test ! -L "$root/$lock"
  test "$(stat -c '%h' "$root/$lock")" = 1
  cmp -s <(printf 'v1\n') "$root/$marker"
  if [[ $(id -u) == 0 ]]; then
    for dir in "$root" "${dirs[@]/#/$root/}"; do
      test "$(stat -c '%u:%g:%a' "$dir")" = '33:33:775'
    done
  fi
}

mkdir "$tmp/first" "$tmp/concurrent"
test -x "$init"
"$php_bin" "$init" "$tmp/first"
check_storage "$tmp/first"
sentinel="$tmp/first/app/private/sentinel.bin"
printf '\x00\x01user data\xff' >"$sentinel"
chmod 0640 "$sentinel"
touch -t 202411290930.10 "$sentinel"
metadata="$(stat -c '%a %u %g %y' "$sentinel")"
checksum="$(sha256sum "$sentinel")"
marker_inode="$(stat -c '%i' "$tmp/first/$marker")"
chmod 0600 "$tmp/first/$lock"
lock_metadata="$(stat -c '%i %a %u %g' "$tmp/first/$lock")"
rmdir "$tmp/first/framework/testing"
"$php_bin" "$init" "$tmp/first"
check_storage "$tmp/first"
test "$(stat -c '%a %u %g %y' "$sentinel")" = "$metadata"
test "$(sha256sum "$sentinel")" = "$checksum"
test "$(stat -c '%i' "$tmp/first/$marker")" = "$marker_inode"
test "$(stat -c '%i %a %u %g' "$tmp/first/$lock")" = "$lock_metadata"

pids=()
for i in {1..4}; do
  "$php_bin" "$init" "$tmp/concurrent" >"$tmp/concurrent-$i.log" 2>&1 &
  pids+=("$!")
done
for pid in "${pids[@]}"; do wait "$pid"; done
check_storage "$tmp/concurrent"
for i in {1..4}; do grep -Fx "init-storage: ok ($tmp/concurrent, v1)" "$tmp/concurrent-$i.log"; done

mkdir "$tmp/hardlink-lock" "$tmp/symlink-lock"
lock_target="$tmp/lock-target"
touch "$lock_target"
chmod 0600 "$lock_target"
ln "$lock_target" "$tmp/hardlink-lock/$lock"
ln -s "$lock_target" "$tmp/symlink-lock/$lock"
target_metadata="$(stat -c '%a %u %g' "$lock_target")"
for root in "$tmp/hardlink-lock" "$tmp/symlink-lock"; do
  status=0
  "$php_bin" "$init" "$root" >"$tmp/invalid-lock.log" 2>&1 || status=$?
  test "$status" = 1
  grep -Fx "init-storage: invalid lock file: $root/$lock" "$tmp/invalid-lock.log"
  test "$(stat -c '%a %u %g' "$lock_target")" = "$target_metadata"
  test ! -e "$root/app"
  test ! -e "$root/$marker"
done

rmdir "$tmp/first/logs"
ln -s /tmp "$tmp/first/logs"
status=0
"$php_bin" "$init" "$tmp/first" >"$tmp/symlink.log" 2>&1 || status=$?
test "$status" = 1
grep -F 'refusing symlink' "$tmp/symlink.log"

grep -Fxq 'COPY --from=build --chown=www-data:www-data /repo/build-report/ /var/www/html/var/edufy-build/' docker/app.Dockerfile
grep -Fxq 'COPY --chmod=755 docker/php/init-storage.php /usr/local/lib/edufy/init-storage.php' docker/app.Dockerfile
test "$(grep -Fc '/var/www/html/var/edufy-build/package-discover.status' tools/bin/image)" = 2
if grep -Fq '/var/www/html/storage/edufy-build/' docker/app.Dockerfile tools/bin/image; then exit 1; fi
grep -Fq "foreach (['docker/php', 'docker/nginx'] as " tools/bin/image
grep -Fq "['rsync', '-a', '--exclude=Dockerfile', \"{\$root}/{\$assetDir}/\", \"{\$ctx}/{\$assetDir}/\"]" tools/bin/image

# Exercise the actual Make recipes with a verified snapshot and an isolated engine double.
export STORAGE_FIXTURE="$tmp" STORAGE_PHP="$php_bin"
"$php_bin" tools/bin/compose-prod --render >"$tmp/compose.yaml"
export SCHOOL_IMAGE="example.invalid/school@sha256:$(printf '%064d' 1)"
export PLATFORM_IMAGE="sha256:$(printf '%064d' 2)"
cat >"$tmp/config.json" <<JSON
{
  "name": "t13-fixture",
  "services": {
    "school-http": {"image": "$SCHOOL_IMAGE", "volumes": [{"type":"volume","source":"school_storage","target":"/var/www/html/storage","volume":{"nocopy":true}}]},
    "school-worker": {"image": "$SCHOOL_IMAGE", "volumes": [{"type":"volume","source":"school_storage","target":"/var/www/html/storage","volume":{"nocopy":true}}]},
    "platform-http": {"image": "$PLATFORM_IMAGE", "volumes": [{"type":"volume","source":"platform_storage","target":"/var/www/html/storage","volume":{"nocopy":true}}]},
    "pgsql": {"volumes": [{"type":"volume","source":"pgsql_data","target":"/var/lib/postgresql/data"}]}
  },
  "volumes": {
    "school_storage": {"name": "custom_school_storage"},
    "platform_storage": {"name": "t13-fixture_platform_storage"},
    "pgsql_data": {"name": "t13-fixture_pgsql_data"}
  }
}
JSON
cat >"$tmp/prod-php" <<'BASH'
#!/usr/bin/env bash
set -euo pipefail
case "$1" in
  tools/bin/release-admit)
    case "$2" in
      --verify-compose)
        snapshot="${3#--compose-file=}"
        cmp "$snapshot" "$STORAGE_FIXTURE/compose.yaml"
        touch "${4#--bundle=}/verified"
        ;;
      *) mkdir "${3#--snapshot-bundle=}"; touch "${3#--snapshot-bundle=}/admitted.env" ;;
    esac
    ;;
  tools/bin/db) : ;;
  -r)
    if [[ "$2" != *tools/bin/release-catalogs* ]]; then
      exec "$STORAGE_PHP" "$@"
    fi
    ;;
  *) exec "$STORAGE_PHP" "$@" ;;
esac
BASH
cat >"$tmp/docker" <<'BASH'
#!/usr/bin/env bash
set -euo pipefail
log="$STORAGE_FIXTURE/commands"
case "$1" in
  compose)
    [[ "$2" == --env-file && "$4" == -f && "$3" == "${5%/*}/bundle/admitted.env" ]]
    test -f "${3%/*}/verified"
    cmp "$5" "$STORAGE_FIXTURE/compose.yaml"
    shift 5
    case "$*" in
      'config --format json') cat "$STORAGE_FIXTURE/config.json" ;;
      'config --services') printf '%s\n' school-http school-worker platform-http pgsql ;;
      'up -d --wait pgsql redis') ;;
      'up -d --wait'*) printf 'up %s %s\n' "$COMPOSE_PARALLEL_LIMIT" "$*" >>"$log" ;;
      'run --rm -T --no-deps platform-http php artisan db:seed'*) echo platform-seed >>"$log" ;;
      'run --rm -T school-http php artisan --version') echo school-artisan >>"$log" ;;
      *) exit 99 ;;
    esac
    ;;
  volume)
    [[ "$*" == 'volume create --label com.docker.compose.project=t13-fixture --label com.docker.compose.volume=school_storage custom_school_storage' ||
       "$*" == 'volume create --label com.docker.compose.project=t13-fixture --label com.docker.compose.volume=platform_storage t13-fixture_platform_storage' ]]
    printf 'volume %s\n' "$7" >>"$log"
    ;;
  run)
    [[ "$#" == 12 && "${*:2:8}" == '--rm --pull=never --network=none --user 0:0 --entrypoint php --mount' &&
       "${12}" == /usr/local/lib/edufy/init-storage.php ]]
    printf 'init %s %s\n' "${10}" "${11}" >>"$log"
    test "${STORAGE_INIT_FAIL:-0}" = 0
    ;;
  *) exit 99 ;;
esac
BASH
chmod +x "$tmp/prod-php" "$tmp/docker"
run_make() {
  : >"$tmp/commands"
  make --no-print-directory -f docker/Makefile PROD_PHP="$tmp/prod-php" PROD_DOCKER="$tmp/docker" \
    PROD_COMPOSE_FILE="$tmp/compose.yaml" RELEASE_BUNDLE="$tmp/release" "$@"
}
assert_commands() {
  diff -u <(printf '%s\n' "$@") "$tmp/commands"
}
school_init="init type=volume,source=custom_school_storage,target=/var/www/html/storage,volume-nocopy $SCHOOL_IMAGE"
platform_init="init type=volume,source=t13-fixture_platform_storage,target=/var/www/html/storage,volume-nocopy $PLATFORM_IMAGE"
unset COMPOSE_PARALLEL_LIMIT ADMITTED_ENV ADMITTED_RECEIPT
export EDUFY_SECRET_MODE=env
run_make prod-up
assert_commands 'volume custom_school_storage' "$school_init" 'volume t13-fixture_platform_storage' "$platform_init" 'up 4 up -d --wait'
COMPOSE_PARALLEL_LIMIT=1 run_make prod-up SERVICE=school-worker FORCE_RECREATE=1
assert_commands 'volume custom_school_storage' "$school_init" 'up 1 up -d --wait --force-recreate school-worker'
run_make prod-deploy-code
assert_commands 'volume custom_school_storage' "$school_init" 'volume t13-fixture_platform_storage' "$platform_init" platform-seed 'up 4 up -d --wait'
run_make prod-db-migrate
assert_commands 'volume t13-fixture_platform_storage' "$platform_init" platform-seed
run_make prod-artisan SERVICE=school ARGS=--version
assert_commands 'volume custom_school_storage' "$school_init" school-artisan
if STORAGE_INIT_FAIL=1 run_make prod-up >"$tmp/failed-rollout.log" 2>&1; then
  echo 'production-storage-init: rollout succeeded after initializer failure' >&2
  exit 1
fi
assert_commands 'volume custom_school_storage' "$school_init"

echo 'production-storage-init: skeleton, marker, user data, four concurrent runs, invalid lock and symlink rejection, image paths and rollout passed'
