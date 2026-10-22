#!/usr/bin/env bash
# Local mirror of .github/workflows/tests.yml jobs (same commands, same tools image), so a mirror push is a confirmation only.
# Usage: helper/tools/ci-local.sh [static|isolation|suites|all] [<base-sha for N-1 compat>]   (default: all, base = merge-base origin/main)
# CI_ONLY=<regex on job/step> runs a subset (e.g. CI_ONLY='^contours/runner$' helper/tools/ci-local.sh static).
# Every step runs (keep-going); summary lines "CI <job>/<step>: OK|FAIL" in storage/helper-logs/ci-local/summary.txt.
set -u
# Bash reads a script lazily: editing this file during a run corrupted the running copy (observed "syntax error" at the
# wait loop). Run from an immutable snapshot instead.
if [ -z "${CI_LOCAL_SNAPSHOT:-}" ]; then
  cd "$(dirname "$0")/../.."; snap=$(mktemp /tmp/ci-local.XXXXXX.sh); cp helper/tools/ci-local.sh "$snap"
  CI_LOCAL_SNAPSHOT=$PWD exec bash "$snap" "$@"
fi
cd "$CI_LOCAL_SNAPSHOT"
# Heavy runs never overlap (watchdog @7c4c245f: gdet2 + gate + ci-local together exhausted pgsql connections and
# broke contour DNS). One host-wide lock for ci-local, par-suites and detached gate/loop runs (wrap: flock <lock> cmd).
EDUFY_HEAVY_LOCK=${EDUFY_HEAVY_LOCK:-/workspace/.edufy-heavy.lock}
if [ -z "${EDUFY_HEAVY_LOCK_HELD:-}" ]; then
  exec 9>"$EDUFY_HEAVY_LOCK"
  flock -n 9 || { echo "heavy-lock: busy ($EDUFY_HEAVY_LOCK), waiting" >&2; flock 9; }
  export EDUFY_HEAVY_LOCK_HELD=1
fi
what=${1:-all}; base=${2:-$(git merge-base HEAD origin/main 2>/dev/null || true)}
export COMPOSER_DISABLE_ENV_FILE=1 EDUFY_TOOLS_UID=$(id -u) EDUFY_TOOLS_GID=$(id -g)
L=storage/helper-logs/ci-local; mkdir -p "$L"
R=$(printf %x $(( $(date +%s) % 16777216 )))  # per-run id suffix
# Source of this run in every log header: watchdogs tell WIP-tree failures (dirty=1) from committed ones.
SRC="ci-local source: head=$(git rev-parse --short HEAD) dirty=$([ -n "$(git status --porcelain --untracked-files=no)" ] && echo 1 || echo 0) at=$(date -u +%FT%TZ)"
echo "$SRC" > "$L/summary.txt"
DC=(docker compose -f docker/compose.tools.yaml)
T() { "${DC[@]}" run --rm -T "$@"; }
step() { # job name -- command...
  local job=$1 name=$2; shift 2; [[ "$job/$name" =~ ${CI_ONLY:-.} ]] || return 0; local log="$L/${job}--${name//[^A-Za-z0-9_.-]/_}.log"
  echo "$SRC" >"$log"
  if "$@" >>"$log" 2>&1; then echo "CI $job/$name: OK" | tee -a "$L/summary.txt"; else echo "CI $job/$name: FAIL (rc=$?, $log)" | tee -a "$L/summary.txt"; fi
}
sync_app() { php tools/bin/lib/vendor-sync.php sync "$1" "$(printf '%q ' "${DC[@]}") run --rm --no-deps -T --entrypoint composer tools -d apps/$1 dump-autoload -o -q" >/dev/null 2>&1 \
  || T --entrypoint composer tools -d "apps/$1" install --prefer-dist --no-interaction --no-progress -q; }

static_jobs() {
  # impact (CI job 'impact': selection must compute against the mirror base)
  step impact select bash -c "php tools/bin/impact ${base:-HEAD~1} HEAD --out=$L/impact.json >/dev/null"
  # workspace
  step workspace check php tools/bin/workspace check
  step workspace manifest php tools/bin/workspace manifest --check
  step workspace schema-context bash -c 'php tools/tests/workspace-schema.php && php tools/tests/workspace-context.php && php tools/tests/new-service-check-readonly.php && php tools/tests/target-architecture-retired-ids.php'
  step workspace copies bash -c 'bash tools/tests/workspace-copy.sh && bash tools/tests/suite-cleanup.sh && bash tools/tests/gate-vendor-freshness.sh'
  step workspace selection bash -c 'bash tools/tests/gate-check-selection.sh && bash tools/tests/impact-native-ledger.sh'
  step workspace negatives bash tools/tests/workspace-negatives.sh
  step workspace install-rerun bash tools/tests/install-rerun.sh
  # CI runner has composer+git; locally git is on the host and Composer runs in the tools image (the script's documented COMPOSER_CMD).
  step workspace locks env COMPOSER_CMD="$(printf '%q ' "${DC[@]}") run --rm -T --entrypoint composer tools" bash -c 'bash tools/tests/lock-branch-independence.sh government && bash tools/tests/lock-branch-independence.sh admin'
  # contracts
  rm -rf storage/hybrid/ci/contracts-base; mkdir -p storage/hybrid/ci/contracts-base
  [ -n "$base" ] && git archive "$base" contracts | tar -x -C storage/hybrid/ci/contracts-base --strip-components=1
  step contracts check T --entrypoint php tools tools/bin/contracts check
  step contracts export T --entrypoint php tools tools/bin/contracts export --check
  step contracts exporter T -e TEST_RUN_ID=ci_export_$R --entrypoint php tools tools/tests/contracts-export.php
  step contracts compat T --entrypoint php tools tools/bin/contracts compat --base-dir=storage/hybrid/ci/contracts-base
  step contracts capabilities T --entrypoint php tools tools/tests/unavailable-capabilities.php
  step contracts negatives T --entrypoint bash tools tools/tests/contracts-negatives.sh
  step contracts wire-unit T -e TEST_RUN_ID=ci_wire_$R --entrypoint bash tools -c 'cd packages/wire && (test -d vendor || composer install -q --no-interaction) && vendor/bin/phpunit'
  step contracts doubles T -e TEST_RUN_ID=ci_doubles_$R --entrypoint php tools tools/bin/contracts doubles
  # quality
  step quality deptrac T --entrypoint bash tools -c 'cd tools/deptrac && ../vendor/bin/deptrac analyse --config-file=layers.yaml --no-progress'
  step quality static-arch T --entrypoint php tools tools/tests/static-arch/run.php
  step quality pint T --entrypoint bash tools -c 'tools/vendor/bin/pint --test && tools/vendor/bin/pint --test $(for f in tools/bin/*; do [ -f "$f" ] && head -1 "$f" | grep -Eq "^(#!.*php|<\?php)" && echo "$f"; done)'
  # ci-negatives + test contours (own pgsql project)
  sync_app school
  step ci-negatives breakages T --entrypoint bash tools tools/tests/ci-negatives.sh
  local P=(-p edufy-ci-local --profile db)
  "${DC[@]}" "${P[@]}" up -d --wait pgsql >/dev/null 2>&1
  # pgsql must resolve inside the compose network (198.18.x = host DNS proxy: container outside the network or pgsql
  # down -> PDO timeouts and cascades); fail the contours preflight loudly instead.
  step contours pgsql-preflight "${DC[@]}" "${P[@]}" run --rm --no-deps -T --entrypoint php test -r '$ip = gethostbyname("pgsql"); echo "pgsql=$ip\n"; exit (str_starts_with($ip, "198.18.") || $ip === "pgsql" || ! @fsockopen($ip, 5432, $e, $m, 5)) ? 1 : 0;'
  step contours ledger "${DC[@]}" "${P[@]}" run --rm --no-deps -T -e TEST_RUN_ID=ci_ledger_$R test ledger
  step contours runner "${DC[@]}" "${P[@]}" run --rm --no-deps -T -e TEST_RUN_ID=ci_runner_$R --entrypoint bash test tools/tests/test-runner.sh
  step contours independence "${DC[@]}" "${P[@]}" run --rm --no-deps -T -e TEST_RUN_ID=ci_indep_$R --entrypoint bash test tools/tests/module-independence.sh
  for p in kernel runtime testing; do
    step contours "pkg-$p" T -e TEST_RUN_ID=ci_pkg_${p}_$R --entrypoint bash tools -c "cd packages/$p && (test -d vendor || composer install -q --no-interaction) && vendor/bin/phpunit"
  done
  step contours pkg-pgsql bash -c "$(printf '%q ' "${DC[@]}" "${P[@]}") run --rm --no-deps -T -e TEST_RUN_ID=ci_pkg_runtime_$R test package runtime --suite pgsql && $(printf '%q ' "${DC[@]}" "${P[@]}") run --rm --no-deps -T -e TEST_RUN_ID=ci_pkg_testing_$R test package testing --suite pgsql"
  "${DC[@]}" "${P[@]}" down -v --remove-orphans >/dev/null 2>&1
  # Same service container as the CI job (image digest, admin user), attached to the tools network; env copied from tests.yml.
  [[ -z "${CI_ONLY:-}" || "db-clean-install/install" =~ $CI_ONLY || "db-clean-install/outbox" =~ $CI_ONLY ]] || return 0
  local pg=ci-local-pg-$$ img; img=$(grep -m1 -o 'pgvector/pgvector:pg16@sha256:[0-9a-f]*' .github/workflows/tests.yml)
  docker run -d --rm --name "$pg" --network docker_tools -e POSTGRES_USER=edufy_ci_admin -e POSTGRES_PASSWORD=disposable-ci-only -e POSTGRES_DB=postgres "$img" >/dev/null
  local i=0; until docker exec "$pg" pg_isready -U edufy_ci_admin -d postgres >/dev/null 2>&1; do
    i=$((i+1)); [ $i -lt 120 ] || { echo "CI db-clean-install/pgsql: FAIL (not ready in 120s)" | tee -a "$L/summary.txt"; docker rm -f "$pg" >/dev/null 2>&1; return 0; }; sleep 1; done
  local E=(-e EDUFY_DB_HOST="$pg" -e EDUFY_DB_PORT=5432 -e EDUFY_DB_ADMIN_USER=edufy_ci_admin -e EDUFY_DB_ADMIN_PASSWORD=disposable-ci-only)
  step db-clean-install apps T -e COMPOSER_MIRROR_PATH_REPOS=1 --entrypoint bash tools -c 'for s in platform identity files notifications moderation ai commerce school government content community public; do composer -d apps/$s install --prefer-dist --no-interaction --no-progress -q || exit 1; done'
  step db-clean-install install T "${E[@]}" -e TEST_RUN_ID=ci_local_$R -e DB_TEST_OUT=storage/helper-logs/ci-local/db-clean-install -e APP_ENV=production -e APP_DEBUG=false \
    -e APP_KEY=base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA= -e CACHE_STORE=array -e SESSION_DRIVER=array -e QUEUE_CONNECTION=sync -e LOG_CHANNEL=stderr \
    --entrypoint bash tools tools/tests/db-clean-install.sh
  step db-clean-install outbox T "${E[@]}" -e TEST_RUN_ID=ci_local_tr_$R --entrypoint bash tools tools/tests/outbox-transport.sh
  docker rm -f "$pg" >/dev/null 2>&1
}
isolation_jobs() {
  for s in $(ls apps); do
    sync_app "$s"
    step isolation "$s" bash -c "$(printf '%q ' "${DC[@]}") run --rm --no-deps -T --entrypoint php tools tools/bin/isolation $s --out=$L/iso && php tools/tests/isolation-gate.php $L/iso/$s.json"
  done
}
suites_jobs() { # CI runs tools/tests/service-suites.sh per service; tools/bin/suite <service> is the same entry
  local lanes=${EDUFY_PAR_LANES:-3} s
  printf '%s\n' $(ls apps) | xargs -P "$lanes" -I{} bash -c 'tools/bin/suite {} > '"$L"'/suites--{}.log 2>&1 && echo "CI suites/{}: OK" || echo "CI suites/{}: FAIL ('"$L"'/suites--{}.log)"' | tee -a "$L/summary.txt"
}
case $what in static) static_jobs ;; isolation) isolation_jobs ;; suites) suites_jobs ;; all) static_jobs; isolation_jobs; suites_jobs ;; esac
echo "ci-local: $(grep -c ': OK' "$L/summary.txt") OK, $(grep -c ': FAIL' "$L/summary.txt") FAIL"; echo CI_LOCAL_DONE
