#!/usr/bin/env bash
# Disposable shell fixtures; never runs real Composer, Docker, application tests or databases.
set -euo pipefail
root=$(cd "$(dirname "$0")/../.." && pwd)
fixture=$(mktemp -d)
trap 'rm -rf "$fixture"' EXIT
mkdir -p "$fixture/repo/helper" "$fixture/repo/tools/bin/lib" "$fixture/bin"
cp -a "$root/helper/tools" "$fixture/repo/helper/"
cp "$root/tools/bin/lib/heavy-run.sh" "$fixture/repo/tools/bin/lib/" 2>/dev/null || true
cd "$fixture/repo"
mkdir -p apps/identity modules/identity/Identity/src contracts
mkdir -p apps/school apps/notifications apps/platform
printf '{"modules":["Identity"]}\n' > apps/identity/service.json
printf '{"modules":[]}\n' > apps/school/service.json
printf '{"modules":[]}\n' > apps/notifications/service.json
printf '{"modules":[]}\n' > apps/platform/service.json
printf '<?php\nnamespace Identity;\nclass Foo {}\n' > modules/identity/Identity/src/Foo.php
printf '{}\n' > contracts/fixture.json
cat > tools/bin/suite <<'MOCK'
#!/usr/bin/env bash
echo "mock suite $*" >> "$MOCK_CALLS"
for owner in school notifications; do
  if [ "${MOCK_ASSERT_OWNER_VENDORS:-0}" = 1 ]; then
    test -f "apps/$owner/vendor/marker" || exit 8
    test "$(stat -c %i "apps/$owner/vendor/marker")" != "$(stat -c %i "$MOCK_SOURCE_REPO/apps/$owner/vendor/marker")" || exit 9
    printf 'snapshot-only\n' > "apps/$owner/vendor/marker"
  fi
  if [ "${MOCK_ASSERT_NO_OWNER_VENDORS:-0}" = 1 ]; then test ! -e "apps/$owner/vendor" || exit 10; fi
done
sleep "${MOCK_SUITE_SLEEP:-0}"
exit "${MOCK_SUITE_RC:-0}"
MOCK
chmod +x tools/bin/suite
git init -q
git config user.name Fixture
git config user.email fixture@example.invalid
printf 'storage/\n.private/\n**/vendor/\n' > .gitignore
printf 'before\n' > tracked
printf 'delete-me\n' > deleted
git add .
git commit -qm fixture
export MOCK_CALLS="$fixture/calls" COMPOSE_DISABLE_ENV_FILE=1
cat > "$fixture/bin/docker" <<'MOCK'
#!/usr/bin/env bash
printf 'docker %s env=%s\n' "$*" "${COMPOSE_DISABLE_ENV_FILE:-missing}" >> "$MOCK_CALLS"
if [[ "$*" = *'-p edufy-precommit-'*' down -v --remove-orphans' ]]; then exit "${MOCK_PRECOMMIT_DOWN_RC:-${MOCK_DOCKER_RC:-0}}"; fi
if [[ "$*" = *'--entrypoint composer tools -d apps/identity install '* ]] && [ -n "${MOCK_PERMISSION_SOURCE:-}" ]; then
  cp "$MOCK_PERMISSION_SOURCE" "$MOCK_PERMISSION_MIRROR" || exit 1
  chmod 600 "$MOCK_PERMISSION_MIRROR" || exit 1
fi
exit "${MOCK_DOCKER_RC:-0}"
MOCK
cat > "$fixture/bin/php" <<'MOCK'
#!/usr/bin/env bash
printf 'php %s\n' "$*" >> "$MOCK_CALLS"
case "$*" in
  'tools/bin/workspace check') sleep "${MOCK_WORKSPACE_SLEEP:-0}"; exit "${MOCK_WORKSPACE_RC:-0}" ;;
  'tools/bin/lib/vendor-sync.php sync '*)
    if [ -n "${MOCK_SYNC_SEQUENCE:-}" ]; then
      cursor=0; [ ! -f "$MOCK_SYNC_STATE" ] || read -r cursor < "$MOCK_SYNC_STATE"
      read -r -a sequence <<< "$MOCK_SYNC_SEQUENCE"
      sync_rc=${sequence[$cursor]:-99}
      printf '%s\n' "$((cursor+1))" > "$MOCK_SYNC_STATE"
      if [ "$cursor" -gt 0 ] && [ "$sync_rc" = 0 ] && [ -n "${MOCK_PERMISSION_SOURCE:-}" ]; then
        chmod --reference="$MOCK_PERMISSION_SOURCE" "$MOCK_PERMISSION_MIRROR" || exit 1
      fi
      exit "$sync_rc"
    fi
    exit "${MOCK_SYNC_RC:-0}" ;;
  'tools/bin/lib/vendor-sync.php check '*)
    if [ -n "${MOCK_PERMISSION_SOURCE:-}" ]; then
      cmp "$MOCK_PERMISSION_SOURCE" "$MOCK_PERMISSION_MIRROR" || exit 1
      [ "$(stat -c %a "$MOCK_PERMISSION_SOURCE")" = "$(stat -c %a "$MOCK_PERMISSION_MIRROR")" ] || exit 1
    fi
    exit "${MOCK_CHECK_RC:-0}" ;;
  'tools/tests/owner-fixture-apps.php identity')
    [ "${MOCK_OWNER_RC:-0}" = 0 ] || exit "$MOCK_OWNER_RC"
    echo 'school notifications'
    exit 0 ;;
esac
exit 0
MOCK
chmod +x "$fixture/bin/"*
export PATH="$fixture/bin:$PATH"
expect_rc() {
  local want=$1 got=0; shift
  "$@" > "$fixture/output" 2>&1 || got=$?
  if [ "$got" != "$want" ]; then cat "$fixture/output"; echo "FAIL expected rc=$want, got=$got: $*" >&2; exit 1; fi
}
# Private checkout machine metadata can contain dangling links; package source
# and checkout symlink entries must still be copied without touching source/index.
mkdir -p .private/package/.agents/skills .private/package/src "$fixture/private-copy-failbin"
printf '{"name":"fixture/private-package"}\n' > .private/package/composer.json
printf '<?php // runtime fixture\n' > .private/package/src/Runtime.php
ln -s src .private/package/runtime-link
ln -s "$fixture/missing-machine-skill" .private/package/.agents/skills/dangling
source helper/tools/lib/snapshot.sh
source helper/tools/lib/snap-cleanup.sh
private_index_before=$(sha256sum .git/index)
private_source_before=$(sha256sum .private/package/src/Runtime.php)
snapshot_create private-fixture
private_snap=$EDUFY_CREATED_SNAPSHOT
expect_rc 0 snapshot_copy_path "$PWD" "$private_snap" .private
cmp .private/package/composer.json "$private_snap/.private/package/composer.json"
cmp .private/package/src/Runtime.php "$private_snap/.private/package/src/Runtime.php"
test "$(readlink "$private_snap/.private/package/runtime-link")" = src
test "$(readlink "$private_snap/.private/package/.agents/skills/dangling")" = "$fixture/missing-machine-skill"
test ! -e "$private_snap/.private/package/.agents/skills/dangling"
test "$(stat -c %i .private/package/src/Runtime.php)" != "$(stat -c %i "$private_snap/.private/package/src/Runtime.php")"
printf 'snapshot-only\n' > "$private_snap/.private/package/runtime-link/Runtime.php"
test "$private_source_before" = "$(sha256sum .private/package/src/Runtime.php)"
test "$private_index_before" = "$(sha256sum .git/index)"
snap_remove "$PWD" "$private_snap" private-fixture
snapshot_create private-copy-error
private_snap=$EDUFY_CREATED_SNAPSHOT
printf '#!/usr/bin/env bash\nexit 7\n' > "$fixture/private-copy-failbin/cp"
chmod +x "$fixture/private-copy-failbin/cp"
export EDUFY_PRIVATE_FIXTURE_SNAPSHOT="$private_snap"
expect_rc 7 env PATH="$fixture/private-copy-failbin:$PATH" bash -c 'source helper/tools/lib/snapshot.sh; snapshot_copy_path "$PWD" "$EDUFY_PRIVATE_FIXTURE_SNAPSHOT" .private'
expect_rc 7 env PATH="$fixture/private-copy-failbin:$PATH" bash -c 'source helper/tools/lib/snapshot.sh; snapshot_copy_vendor_tree .private/package "$EDUFY_PRIVATE_FIXTURE_SNAPSHOT/vendor-copy-error"'
snap_remove "$PWD" "$private_snap" private-copy-error
# OwnerApplications::serve writes exactly runs/<TEST_RUN_ID>/owner-<service>.log.
# Preserve only that raw server log, with its app-relative path, before cleanup.
snapshot_create owner-server-log
owner_log_snap=$EDUFY_CREATED_SNAPSHOT
owner_log_rel=apps/identity/storage/framework/testing/runs/serverlog_fixture/owner-platform.log
owner_log_dir="$owner_log_snap/$(dirname "$owner_log_rel")"
mkdir -p "$owner_log_dir/nested"
printf 'synthetic-owner-server-diagnostic\n' > "$fixture/expected-owner-server.log"
cp "$fixture/expected-owner-server.log" "$owner_log_snap/$owner_log_rel"
printf 'synthetic-private-config\n' > "$owner_log_dir/credentials.json"
printf 'synthetic-private-config\n' > "$owner_log_dir/.env"
printf 'synthetic-private-config\n' > "$owner_log_dir/config.php"
printf 'unrelated-log\n' > "$owner_log_dir/laravel.log"
printf 'unrelated-log\n' > "$owner_log_dir/nested/owner-platform.log"
export EDUFY_OWNER_LOG_SNAPSHOT="$owner_log_snap"
expect_rc 1 snap_remove "$fixture/not-the-owner" "$owner_log_snap" wrong-log-owner
test -d "$owner_log_snap"
expect_rc 1 env PATH="$fixture/private-copy-failbin:$PATH" bash -c 'source helper/tools/lib/snap-cleanup.sh; snap_remove "$PWD" "$EDUFY_OWNER_LOG_SNAPSHOT" owner-log-copy-error'
test -d "$owner_log_snap"
cmp "$fixture/expected-owner-server.log" "$owner_log_snap/$owner_log_rel"
snap_remove "$PWD" "$owner_log_snap" owner-server-log
cmp "$fixture/expected-owner-server.log" "storage/helper-logs/owner-server-log/$owner_log_rel"
test "$(find storage/helper-logs/owner-server-log -type f | wc -l)" = 1
test ! -e storage/helper-logs/owner-server-log/apps/identity/storage/framework/testing/runs/serverlog_fixture/credentials.json
test ! -e storage/helper-logs/owner-server-log/apps/identity/storage/framework/testing/runs/serverlog_fixture/.env
test ! -e "$owner_log_snap"
expect_rc 2 bash helper/tools/ci-local.sh unknown
expect_rc 2 env CI_ONLY='[broken' bash helper/tools/ci-local.sh static
expect_rc 2 env CI_ONLY='^no-such/job$' bash helper/tools/ci-local.sh static
expect_rc 2 bash helper/tools/par-suites.sh ../escape identity:Identity:unit
expect_rc 2 bash helper/tools/par-suites.sh --stop ../escape
expect_rc 2 env CI_LIGHT=1 CI_ONLY='^workspace/check$' CI_LOCAL_DIR=storage/helper-logs/../../escape bash helper/tools/ci-local.sh static
expect_rc 1 env CI_LIGHT=1 CI_ONLY='^workspace/check$' MOCK_WORKSPACE_RC=7 bash helper/tools/ci-local.sh static
expect_rc 0 env CI_LIGHT=1 CI_ONLY='^workspace/check$' bash helper/tools/ci-local.sh static
if rg -q 'vendor-sync|pgsql|composer.*install|docker run ' "$MOCK_CALLS"; then cat "$MOCK_CALLS"; echo 'FAIL light selection prepared unselected resources'; exit 1; fi
if rg -q 'env=missing' "$MOCK_CALLS"; then echo 'FAIL Compose env file guard missing'; exit 1; fi
test "$(sed -n 's/.* -p \([^ ]*\) .*/\1/p' "$MOCK_CALLS" | sort -u | wc -l)" = 2
expect_rc 1 env MOCK_SUITE_RC=7 bash helper/tools/par-suites.sh failed identity:Identity:unit
rg -q '^RESULT identity Identity unit rc=7$' "$fixture/output"
test ! -e storage/helper-logs/par-failed.active
expect_rc 3 env MOCK_SUITE_RC=3 bash helper/tools/par-suites.sh empty identity:Identity:unit
expect_rc 0 bash helper/tools/par-suites.sh passed identity:Identity:unit
# Existing ignored fixture-owner vendors are candidate inputs for DB tuples only.
mkdir -p apps/school/vendor apps/notifications/vendor
printf 'host-school\n' > apps/school/vendor/marker
printf 'host-notifications\n' > apps/notifications/vendor/marker
export MOCK_SOURCE_REPO=$PWD
owner_index_before=$(sha256sum .git/index)
owner_calls_before=$(grep -c '^php tools/tests/owner-fixture-apps.php ' "$MOCK_CALLS") || owner_calls_before=0
expect_rc 0 env MOCK_ASSERT_NO_OWNER_VENDORS=1 bash helper/tools/par-suites.sh unit-owner-inputs identity:Identity:unit
owner_calls_after=$(grep -c '^php tools/tests/owner-fixture-apps.php ' "$MOCK_CALLS") || owner_calls_after=0
test "$owner_calls_after" = "$owner_calls_before"
expect_rc 0 env MOCK_ASSERT_OWNER_VENDORS=1 bash helper/tools/par-suites.sh db-owner-inputs identity:Identity:application identity:Identity:integration
owner_calls_after=$(grep -c '^php tools/tests/owner-fixture-apps.php ' "$MOCK_CALLS")
test "$owner_calls_after" = "$((owner_calls_before+1))"
test "$(cat apps/school/vendor/marker)" = host-school
test "$(cat apps/notifications/vendor/marker)" = host-notifications
test "$owner_index_before" = "$(sha256sum .git/index)"
expect_rc 1 env MOCK_OWNER_RC=65 bash helper/tools/par-suites.sh invalid-owner-inputs identity:Identity:application
test ! -e storage/helper-logs/par-invalid-owner-inputs.active
env MOCK_SUITE_SLEEP=15 bash helper/tools/par-suites.sh stoppable identity:Identity:unit > "$fixture/stop-output" 2>&1 &
stop_pid=$!
for ((i=0; i<100; i++)); do rg -q 'worktree=' "$fixture/stop-output" && break; sleep .05; done
sleep .2
bash helper/tools/par-suites.sh --stop stoppable
stop_rc=0; wait "$stop_pid" || stop_rc=$?
test "$stop_rc" = 143
test ! -e storage/helper-logs/par-stoppable.active
stop_snap=$(sed -n 's/.* worktree=\([^ ]*\) .*/\1/p' "$fixture/stop-output")
test ! -d "$stop_snap"
expect_rc 1 env CI_ONLY='^suites/identity$' MOCK_SUITE_RC=7 bash helper/tools/ci-local.sh suites
# A real timeout is a failed check; no application/DB work is involved.
expect_rc 1 env CI_LIGHT=1 CI_ONLY='^workspace/check$' EDUFY_STEP_TIMEOUT=1 MOCK_WORKSPACE_SLEEP=3 bash helper/tools/ci-local.sh static
rg -q 'rc=124' "$fixture/output"
# Interrupts must preserve logs, remove the snapshot, and tear down only the run project.
env CI_LIGHT=1 CI_ONLY='^workspace/check$' MOCK_WORKSPACE_SLEEP=15 bash helper/tools/ci-local.sh static > "$fixture/term-output" 2>&1 &
interrupt_pid=$!
for ((i=0; i<100; i++)); do rg -q 'worktree=' "$fixture/term-output" && break; sleep .05; done
sleep .2
kill -TERM "$interrupt_pid"
interrupt_rc=0; wait "$interrupt_pid" || interrupt_rc=$?
test "$interrupt_rc" = 143
term_snap=$(sed -n 's/.* worktree=\([^ ]*\) .*/\1/p' "$fixture/term-output")
test ! -d "$term_snap"
term_logs=$(sed -n 's/.* logs=\([^ ]*\).*/\1/p' "$fixture/term-output")
test -f "$term_logs/summary.txt"
source helper/tools/lib/snapshot.sh
printf 'staged-before\n' > staged-file
git add staged-file
printf 'unstaged-after\n' > staged-file
printf 'intent\n' > intent-file
git add -N intent-file
rm -- deleted
index_before=$(sha256sum .git/index)
printf 'after\n' > tracked
printf 'untracked\n' > new-file
mkdir -p tools/vendor
printf 'marker\n' > tools/vendor/marker
ln -s "$PWD/tools/vendor/marker" tools/vendor/linked-marker
ln -s marker tools/vendor/relative-marker
mkdir -p tools/vendor/orchestra/testbench-core/laravel "$fixture/external-vendor"
ln -s /app/storage/hybrid/gate/retired/isolation/school/vendor tools/vendor/orchestra/testbench-core/laravel/vendor
printf 'external-runtime\n' > "$fixture/external-vendor/Runtime.php"
ln -s "$fixture/external-vendor" "$fixture/external-vendor/self"
ln -s "$fixture/external-vendor" tools/vendor/external-package
snapshot_create fixture
snap=$EDUFY_CREATED_SNAPSHOT
test "$(cat "$snap/tracked")" = after
test "$(cat "$snap/new-file")" = untracked
test "$(cat "$snap/staged-file")" = unstaged-after
test "$(cat "$snap/intent-file")" = intent
test ! -e "$snap/deleted"
test "$index_before" = "$(sha256sum .git/index)"
snapshot_copy_path "$PWD" "$snap" tools/vendor
test "$(readlink "$snap/tools/vendor/orchestra/testbench-core/laravel/vendor")" = /app/storage/hybrid/gate/retired/isolation/school/vendor
test ! -e "$snap/tools/vendor/orchestra/testbench-core/laravel/vendor"
test "$(readlink "$snap/tools/vendor/relative-marker")" = marker
test ! -L "$snap/tools/vendor/external-package"
test -L "$snap/tools/vendor/external-package/self"
printf 'snapshot-external-change\n' > "$snap/tools/vendor/external-package/self/Runtime.php"
test "$(cat "$fixture/external-vendor/Runtime.php")" = external-runtime
printf 'changed\n' > "$snap/tools/vendor/marker"
test "$(cat tools/vendor/marker)" = marker
printf 'linked-change\n' > "$snap/tools/vendor/linked-marker"
test "$(cat tools/vendor/marker)" = marker
test ! -L "$snap/tools/vendor/linked-marker"
source helper/tools/lib/snap-cleanup.sh
expect_rc 1 snap_remove "$PWD" "$PWD" fixture
mkdir -p "$snap/storage/helper-logs"
printf 'evidence\n' > "$snap/storage/helper-logs/receipt.log"
export EDUFY_FIXTURE_SNAPSHOT="$snap"
mkdir "$fixture/failbin"
printf '#!/usr/bin/env bash\nexit 1\n' > "$fixture/failbin/cp"
chmod +x "$fixture/failbin/cp"
expect_rc 1 env PATH="$fixture/failbin:$PATH" bash -c 'source helper/tools/lib/snap-cleanup.sh; snap_remove "$PWD" "$EDUFY_FIXTURE_SNAPSHOT" copy-failure'
test -d "$snap"
snap_remove "$PWD" "$snap" fixture
test ! -e "$snap"
test "$(cat storage/helper-logs/fixture/helper-logs/receipt.log)" = evidence
source helper/tools/lib/vendor.sh
DC=(docker compose -f docker/compose.tools.yaml -p fixture)
: > "$MOCK_CALLS"
expect_rc 1 env MOCK_SYNC_RC=1 bash -c 'source helper/tools/lib/vendor.sh; DC=(docker compose); sync_app identity'
! rg -q 'composer' "$MOCK_CALLS"
expect_rc 1 env MOCK_SYNC_RC=0 MOCK_CHECK_RC=1 bash -c 'source helper/tools/lib/vendor.sh; DC=(docker compose); sync_app identity'
export MOCK_SYNC_STATE="$fixture/vendor-sync-state"
printf 'mode-fixture\n' > "$fixture/vendor-mode-source"
chmod 755 "$fixture/vendor-mode-source"
expect_rc 0 env MOCK_SYNC_SEQUENCE='2 0' MOCK_PERMISSION_SOURCE="$fixture/vendor-mode-source" MOCK_PERMISSION_MIRROR="$fixture/vendor-mode-mirror" bash -c 'source helper/tools/lib/vendor.sh; DC=(docker compose); sync_app identity'
rg -q 'vendor-sync.php mark identity' "$MOCK_CALLS"
rg -q 'vendor-sync.php check identity' "$MOCK_CALLS"
test "$(stat -c %a "$fixture/vendor-mode-mirror")" = 755
for normalization_rc in 1 2 19; do
  : > "$MOCK_CALLS"
  printf '0\n' > "$MOCK_SYNC_STATE"
  expect_rc 1 env MOCK_SYNC_SEQUENCE="2 $normalization_rc" MOCK_PERMISSION_SOURCE="$fixture/vendor-mode-source" MOCK_PERMISSION_MIRROR="$fixture/vendor-mode-mirror" bash -c 'source helper/tools/lib/vendor.sh; DC=(docker compose); sync_app identity'
  test "$(grep -c '^docker .* apps/identity install ' "$MOCK_CALLS")" = 1
  test "$(grep -c '^php tools/bin/lib/vendor-sync.php sync identity ' "$MOCK_CALLS")" = 2
  test "$(grep '^php tools/bin/lib/vendor-sync.php sync identity ' "$MOCK_CALLS" | sort -u | wc -l)" = 1
  ! rg -q 'vendor-sync.php check identity' "$MOCK_CALLS"
done
# Exercise precommit's process rc, exact expected tuples and no-tests smoke policy.
mv helper/tools/ci-local.sh helper/tools/ci-local.real
cat > helper/tools/ci-local.sh <<'MOCK'
#!/usr/bin/env bash
for name in workspace/check workspace/manifest quality/pint contracts/compat; do echo "CI $name: OK"; done
exit "${MOCK_CI_RC:-0}"
MOCK
mv helper/tools/par-suites.sh helper/tools/par-suites.real
cat > helper/tools/par-suites.sh <<'MOCK'
#!/usr/bin/env bash
echo mock-par-start >> "$MOCK_CALLS"
if [ "${MOCK_ASSERT_RELEASE_BEFORE_PAR:-0}" = 1 ]; then
  last_project_command=$(grep '^docker .* -p edufy-precommit-' "$MOCK_CALLS" | tail -1)
  [[ "$last_project_command" = *' down -v --remove-orphans env=1' ]] || exit 8
fi
if [ "${MOCK_RESULT_MISSING:-0}" != 1 ]; then echo "RESULT identity Identity integration rc=${MOCK_RESULT_RC:-0}"; fi
exit "${MOCK_PAR_RC:-0}"
MOCK
chmod +x helper/tools/{ci-local,par-suites}.sh
printf '\n' >> modules/identity/Identity/src/Foo.php
expect_rc 0 env MOCK_ASSERT_RELEASE_BEFORE_PAR=1 bash helper/tools/precommit.sh
: > "$MOCK_CALLS"
expect_rc 1 env MOCK_PRECOMMIT_DOWN_RC=7 bash helper/tools/precommit.sh
! rg -q '^mock-par-start$' "$MOCK_CALLS"
expect_rc 1 env MOCK_RESULT_MISSING=1 bash helper/tools/precommit.sh
expect_rc 1 env MOCK_PAR_RC=7 bash helper/tools/precommit.sh
expect_rc 1 env MOCK_PAR_RC=3 bash helper/tools/precommit.sh
expect_rc 1 env MOCK_CI_RC=7 bash helper/tools/precommit.sh
expect_rc 1 env MOCK_RESULT_RC=3 MOCK_PAR_RC=3 MOCK_DOCKER_RC=7 bash helper/tools/precommit.sh
expect_rc 0 env MOCK_ASSERT_RELEASE_BEFORE_PAR=1 MOCK_RESULT_RC=3 MOCK_PAR_RC=3 bash helper/tools/precommit.sh
rg -q 'no behavioral proof' "$fixture/output"
! rg -q 'manifest --write' "$MOCK_CALLS"
bash helper/tools/heavy-lock-selftest.sh
echo 'harness selftest: OK (selection, propagation, snapshots, independent vendor, strict sync, locks)'
