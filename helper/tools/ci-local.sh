#!/usr/bin/env bash
# Local mirror of .github/workflows/tests.yml jobs (same commands, same tools image), so a mirror push is a confirmation only.
# Usage: helper/tools/ci-local.sh [static|isolation|suites|all] [<base-sha for N-1 compat>]   (default: all, base = merge-base origin/main)
# Every step runs (keep-going); summary lines "CI <job>/<step>: OK|FAIL" in storage/helper-logs/ci-local/summary.txt.
set -u
cd "$(dirname "$0")/../.."
what=${1:-all}; base=${2:-$(git merge-base HEAD origin/main 2>/dev/null || true)}
export COMPOSER_DISABLE_ENV_FILE=1 EDUFY_TOOLS_UID=$(id -u) EDUFY_TOOLS_GID=$(id -g)
L=storage/helper-logs/ci-local; mkdir -p "$L"; : > "$L/summary.txt"
DC=(docker compose -f docker/compose.tools.yaml)
T() { "${DC[@]}" run --rm -T "$@"; }
step() { # job name -- command...
  local job=$1 name=$2; shift 2; local log="$L/${job}--${name//[^A-Za-z0-9_.-]/_}.log"
  if "$@" >"$log" 2>&1; then echo "CI $job/$name: OK" | tee -a "$L/summary.txt"; else echo "CI $job/$name: FAIL (rc=$?, $log)" | tee -a "$L/summary.txt"; fi
}
sync_app() { php tools/bin/lib/vendor-sync.php sync "$1" "$(printf '%q ' "${DC[@]}") run --rm --no-deps -T --entrypoint composer tools -d apps/$1 dump-autoload -o -q" >/dev/null 2>&1 \
  || T --entrypoint composer tools -d "apps/$1" install --prefer-dist --no-interaction --no-progress -q; }

static_jobs() {
  # workspace
  step workspace check php tools/bin/workspace check
  step workspace manifest php tools/bin/workspace manifest --check
  step workspace schema-context bash -c 'php tools/tests/workspace-schema.php && php tools/tests/workspace-context.php && php tools/tests/new-service-check-readonly.php && php tools/tests/target-architecture-retired-ids.php'
  step workspace copies bash -c 'bash tools/tests/workspace-copy.sh && bash tools/tests/suite-cleanup.sh && bash tools/tests/gate-vendor-freshness.sh'
  step workspace selection bash -c 'bash tools/tests/gate-check-selection.sh && bash tools/tests/impact-native-ledger.sh'
  step workspace negatives bash tools/tests/workspace-negatives.sh
  step workspace install-rerun bash tools/tests/install-rerun.sh
  step workspace locks bash -c 'bash tools/tests/lock-branch-independence.sh government && bash tools/tests/lock-branch-independence.sh admin'
  # contracts
  rm -rf storage/hybrid/ci/contracts-base; mkdir -p storage/hybrid/ci/contracts-base
  [ -n "$base" ] && git archive "$base" contracts | tar -x -C storage/hybrid/ci/contracts-base --strip-components=1
  step contracts check T --entrypoint php tools tools/bin/contracts check
  step contracts export T --entrypoint php tools tools/bin/contracts export --check
  step contracts exporter T -e TEST_RUN_ID=ci_export --entrypoint php tools tools/tests/contracts-export.php
  step contracts compat T --entrypoint php tools tools/bin/contracts compat --base-dir=storage/hybrid/ci/contracts-base
  step contracts capabilities T --entrypoint php tools tools/tests/unavailable-capabilities.php
  step contracts negatives T --entrypoint bash tools tools/tests/contracts-negatives.sh
  step contracts wire-unit T -e TEST_RUN_ID=ci_wire --entrypoint bash tools -c 'cd packages/wire && (test -d vendor || composer install -q --no-interaction) && vendor/bin/phpunit'
  step contracts doubles T -e TEST_RUN_ID=ci_doubles --entrypoint php tools tools/bin/contracts doubles
  # quality
  step quality deptrac T --entrypoint bash tools -c 'cd tools/deptrac && ../vendor/bin/deptrac analyse --config-file=layers.yaml --no-progress'
  step quality static-arch T --entrypoint php tools tools/tests/static-arch/run.php
  step quality pint T --entrypoint bash tools -c 'tools/vendor/bin/pint --test && tools/vendor/bin/pint --test $(grep -l "^<?php" tools/bin/* 2>/dev/null)'
  # ci-negatives + test contours (own pgsql project)
  sync_app school
  step ci-negatives breakages T --entrypoint bash tools tools/tests/ci-negatives.sh
  local P=(-p edufy-ci-local --profile db)
  "${DC[@]}" "${P[@]}" up -d --wait pgsql >/dev/null 2>&1
  step contours ledger "${DC[@]}" "${P[@]}" run --rm --no-deps -T -e TEST_RUN_ID=ci_ledger test ledger
  step contours runner "${DC[@]}" "${P[@]}" run --rm --no-deps -T -e TEST_RUN_ID=ci_runner --entrypoint bash test tools/tests/test-runner.sh
  step contours independence "${DC[@]}" "${P[@]}" run --rm --no-deps -T -e TEST_RUN_ID=ci_indep --entrypoint bash test tools/tests/module-independence.sh
  for p in kernel runtime testing; do
    step contours "pkg-$p" T -e TEST_RUN_ID=ci_pkg_$p --entrypoint bash tools -c "cd packages/$p && (test -d vendor || composer install -q --no-interaction) && vendor/bin/phpunit"
  done
  step contours pkg-pgsql bash -c "$(printf '%q ' "${DC[@]}" "${P[@]}") run --rm --no-deps -T -e TEST_RUN_ID=ci_pkg_runtime test package runtime --suite pgsql && $(printf '%q ' "${DC[@]}" "${P[@]}") run --rm --no-deps -T -e TEST_RUN_ID=ci_pkg_testing test package testing --suite pgsql"
  "${DC[@]}" "${P[@]}" down -v --remove-orphans >/dev/null 2>&1
  step db-clean-install install bash tools/tests/db-clean-install.sh
  step db-clean-install outbox bash tools/tests/outbox-transport.sh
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
