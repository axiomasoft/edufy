#!/usr/bin/env bash
set -euo pipefail

# Независимые baseline SHA (без silent fallback!), свежий per-run TEST_RUN_ID, CANDIDATE_SHA и OUT_DIR (Audit B2 #7, #45; B3 #1, #25-#27; B4 #16-#19, #22; B5 #14-#16, #18)
SCRIPT_SELF="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)/$(basename "${BASH_SOURCE[0]}")"
: "${EDUFY_BASE_SHA:?EDUFY_BASE_SHA must be set to the committed plan baseline SHA recorded in preflight}"
: "${AGELTO_BASE_SHA:?AGELTO_BASE_SHA must be set to the immutable Agelto baseline SHA recorded in preflight}"
[[ "${EDUFY_BASE_SHA}" =~ ^[0-9a-f]{40}$ ]] || { echo "FAIL: EDUFY_BASE_SHA must be 40 lowercase hex chars" >&2; exit 2; }
[[ "${AGELTO_BASE_SHA}" =~ ^[0-9a-f]{40}$ ]] || { echo "FAIL: AGELTO_BASE_SHA must be 40 lowercase hex chars" >&2; exit 2; }
cd "$(dirname "${SCRIPT_SELF}")/../.."
export EDUFY_BASE_SHA AGELTO_BASE_SHA
export CANDIDATE_SHA="${CANDIDATE_SHA:-$(git rev-parse HEAD)}"
[[ "${CANDIDATE_SHA}" == "$(git rev-parse HEAD)" ]] || { echo "FAIL: HEAD changed" >&2; exit 2; }
export OUT_DIR="${OUT_DIR:-storage/hybrid/packs-int/P9.4}"
if [[ "${OUT_DIR}" == ../* || "${OUT_DIR}" == *"/../"* || "${OUT_DIR}" == *"/.." ]]; then
  OUT_DIR="$(realpath -m -- "${OUT_DIR}")"
fi
export TEST_RUN_ID="${TEST_RUN_ID:-p94_$(date -u +%m%d%H%M%S)_$$}"
[[ "${TEST_RUN_ID}" =~ ^[a-z][a-z0-9_]{0,31}$ ]] || { echo "FAIL: invalid TEST_RUN_ID '${TEST_RUN_ID}'" >&2; exit 2; }
export EDUFY_DB_HOST="${EDUFY_DB_HOST:-pgsql}"
export EDUFY_DB_PORT="${EDUFY_DB_PORT:-5432}"
export EDUFY_DB_DATABASE="edufy_clean_${TEST_RUN_ID}"
export EDUFY_DB_DISPOSABLE=1
export DB_TEST_OUT="${OUT_DIR}/db"

mkdir -p "${OUT_DIR}"/{isolation,db,matrix,junit,contracts-base}

host_php86=0
if php -r 'exit(PHP_VERSION_ID >= 80600 ? 0 : 1);' 2>/dev/null; then
  host_php86=1
fi
agelto_path=/home/vostrikov/projects/agelto/agelto

host_php_binary() {
  local bin
  for bin in php8.4 php php8.5 php8.6; do
    if "$bin" -r 'exit(PHP_VERSION_ID >= 80400 ? 0 : 1);' 2>/dev/null; then
      printf '%s\n' "$bin"
      return
    fi
  done
  echo 'P9.4 requires host PHP >= 8.4 for Git operations' >&2
  return 1
}

run_tools() {
  local entrypoint="$1" var
  shift
  local -x APP_ENV=testing APP_KEY=base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=
  local -x COMPOSER_MIRROR_PATH_REPOS=1
  # The disposable PG service has no published port. Join its Compose network even with host PHP 8.6.
  if [[ "${host_php86}" == 1 && -z "${tools_network:-}" ]]; then
    "${entrypoint}" "$@"
    return
  fi

  configure_tools_user || return
  local -a args=(run --rm -i --pull=never --user "${EDUFY_TOOLS_UID}:${EDUFY_TOOLS_GID}" --entrypoint "${entrypoint}" -v "$PWD:/app" -w /app)
  if [[ -n "${tools_network:-}" ]]; then
    args+=(--network "${tools_network}")
  elif [[ "${tools_need_db:-}" == 1 ]]; then
    args+=(--network host)
  fi
  if [[ "${OUT_DIR}" == /* ]]; then
    args+=(-v "${OUT_DIR}:${OUT_DIR}")
  fi
  args+=(-e APP_ENV -e APP_KEY -e COMPOSER_MIRROR_PATH_REPOS -e COMPOSER_ALLOW_SUPERUSER=1
    -e COMPOSER_HOME=/app/storage/hybrid/tools/composer-home -e COMPOSER_CACHE_DIR=/app/storage/hybrid/tools/composer-cache)
  while IFS= read -r var; do
    case "${var}" in
      EDUFY_DB_*|DB_*|TEST_RUN_ID|AGELTO_BASE_SHA|K1_RECEIPT_OUT|K2_RECEIPT_OUT|COMPOSER_DISABLE_NETWORK)
        args+=(-e "${var}") ;;
    esac
  done < <(compgen -e)
  docker "${args[@]}" edufy/tools:local "$@"
}

run_php() {
  run_tools php "$@"
}

configure_tools_user() {
  local uid gid security
  uid="$(id -u)" gid="$(id -g)"
  if [[ -z "${EDUFY_TOOLS_UID:-}" || -z "${EDUFY_TOOLS_GID:-}" ]]; then
    security="$(docker info --format '{{json .SecurityOptions}}')" || return
    if [[ "${security}" == *name=rootless* ]]; then
      uid=0 gid=0
    fi
  fi
  export EDUFY_TOOLS_UID="${EDUFY_TOOLS_UID:-${uid}}" EDUFY_TOOLS_GID="${EDUFY_TOOLS_GID:-${gid}}"
}

acceptance_db_compose() {
  configure_tools_user || return
  COMPOSE_DISABLE_ENV_FILE=1 docker compose -f docker/compose.tools.yaml -p "${PACKS_INT_PG_PROJECT}" --profile db "$@"
}

own_disposable_db() {
  if [[ -z "${EDUFY_DB_ADMIN_USER:-}" && -z "${PACKS_INT_PG_PROJECT:-}" ]]; then
    export PACKS_INT_PG_PROJECT="edufy-p94-${TEST_RUN_ID}-$$"
    trap cleanup_disposable_db EXIT
  fi
}

cleanup_disposable_db() {
  local rc=$?
  acceptance_db_compose down -v --remove-orphans >&2 || { [[ "${rc}" != 0 ]] || rc=1; }
  exit "${rc}"
}

prepare_disposable_db() {
  tools_need_db=1
  if [[ -z "${EDUFY_DB_ADMIN_USER:-}" ]]; then
    acceptance_db_compose up -d --wait pgsql >&2
    tools_network="${PACKS_INT_PG_PROJECT}_tools"
    export EDUFY_DB_ADMIN_USER=edufy_baseline EDUFY_DB_ADMIN_PASSWORD=disposable-baseline-only
    export EDUFY_DB_HOST=pgsql EDUFY_DB_PORT=5432
  fi
  : "${EDUFY_DB_ADMIN_PASSWORD:?EDUFY_DB_ADMIN_PASSWORD must be set for PG19 checks}"
}

# An interrupted suite install can leave installed.json and the autoloader but no path packages.
prepare_runtime_vendors() (
  local app
  mkdir -p storage/hybrid
  exec 9>storage/hybrid/.suite-install.lock
  flock -w "${EDUFY_HEAVY_LOCK_TIMEOUT:-60}" 9
  export COMPOSER_DISABLE_NETWORK=1
  for app in "$@"; do
    run_tools composer --working-dir="apps/${app}" install --no-interaction --no-plugins --no-scripts --no-progress
    run_php -r '
      require "tools/bin/lib/test-vendor.php";
      EdufyTools\testVendorSync(getcwd(), $argv[1]);
      require "apps/".$argv[1]."/vendor/autoload.php";
    ' "${app}"
  done
)

install_clean_private() (
  local checkout="$1" workspace="$PWD" primary fallback
  cd "${checkout}"
  if [[ -z "${EDUFY_PRIVATE_LOCAL_ROOT+x}" ]]; then
    "${host_php}" tools/bin/fetch-private
  else
    local mirror_root manifest=architecture/manifests/private-packages.json
    mirror_root="$(cd "${workspace}" && realpath -e -- "${EDUFY_PRIVATE_LOCAL_ROOT}")"
    [[ -d "${mirror_root}" ]]
    local id mirror_name
    local -a primary_ids=() fallback_ids=()
    while IFS=$'\t' read -r id mirror_name; do
      if [[ -e "${mirror_root}/${mirror_name}" || -L "${mirror_root}/${mirror_name}" ]]; then
        primary_ids+=("${id}")
      else
        fallback_ids+=("${id}")
      fi
    done < <(jq -r '.repositories[] | [.id, (.local_dir // .id)] | @tsv' "${manifest}")
    if (( ${#primary_ids[@]} )); then
      primary="$(IFS=,; printf '%s' "${primary_ids[*]}")"
      EDUFY_PRIVATE_LOCAL_ROOT="${mirror_root}" "${host_php}" tools/bin/fetch-private --only="${primary}"
    fi
    if (( ${#fallback_ids[@]} )); then
      fallback="$(IFS=,; printf '%s' "${fallback_ids[*]}")"
      jq 'del(.repositories[].local_dir)' "${manifest}" > .fallback-private-manifest.json
      EDUFY_PRIVATE_LOCAL_ROOT="${workspace}/.private" EDUFY_PRIVATE_OFFLINE=1 \
        "${host_php}" tools/bin/fetch-private --manifest=.fallback-private-manifest.json --only="${fallback}"
    fi
  fi
  "${host_php}" tools/bin/fetch-private --check
)

# --- БЛОК 1: Чистая установка пинов в изолированном temp-каталоге (Proof 1a), workspace check и 14 locks ---
block_1() {
  local host_php
  host_php="$(host_php_binary)"
  clean_dir="$(mktemp -d "${TMPDIR:-/tmp}/edufy-clean-private.XXXXXX")"
  trap 'rm -rf -- "${clean_dir}"' EXIT

  # Чистая установка .private в изолированный каталог (доказывает воспроизводимость с нуля, не только --check!)
  test ! -e "${clean_dir}/.private"
  jq -e '.not_yet_required == [] and all(.. | strings; test("<SHA_[^>]*>") | not)
    and all(.repositories[]; .commit | test("\\A[0-9a-f]{40}\\z"))' architecture/manifests/private-packages.json
  git archive "${CANDIDATE_SHA}" | tar -x -C "${clean_dir}"
  install_clean_private "${clean_dir}"

  "${host_php}" tools/bin/fetch-private --check
  FETCH_PRIVATE_PHP="${host_php}" bash tools/tests/fetch-private-negatives.sh
  run_php tools/bin/workspace check
  run_php tools/bin/workspace manifest --check
  local apps=(apps/*/composer.json) app
  [[ "${#apps[@]}" -eq 14 ]]
  for app in "${apps[@]}"; do
    (
      export COMPOSER_DISABLE_NETWORK=1
      run_tools composer --working-dir="$(dirname "${app}")" validate --strict --no-check-publish
      run_tools composer --working-dir="$(dirname "${app}")" install --dry-run --no-interaction --no-plugins --no-scripts
      jq -e '.require.php == "~8.6.0"' "${app}"
      jq -e '.platform.php == "~8.6.0" and any(.packages[]; .name == "brick/math" and (.version | test("^v?1[.]")))' "${app%.json}.lock"
    )
  done
  for app in admin student; do
    jq -e '.require["edufy/wire"] | strings | length > 0' "apps/${app}/composer.json" >/dev/null
  done
}

# --- БЛОК 2: Контракты, реальный N-1 contracts compat (FROZEN jq), Deptrac и 14/14 isolation (admin > 0) ---
block_2() {
  run_php tools/bin/contracts check
  run_php tools/bin/contracts export --check
  run_php tools/bin/contracts doubles

  rm -rf "${OUT_DIR}/contracts-base" && mkdir -p "${OUT_DIR}/contracts-base"
  git archive "${EDUFY_BASE_SHA}" contracts | tar -x --strip-components=1 -C "${OUT_DIR}/contracts-base"
  test -d "${OUT_DIR}/contracts-base/_shared"
  run_php tools/bin/contracts compat --base-dir="${OUT_DIR}/contracts-base" --out="${OUT_DIR}/contracts-compat.json"
  jq -e '(has("base") | not) and (.note == null) and (.base_operations > 0) and (.compared_operations > 0) and (.base_events > 0) and (.compared_events > 0) and (.breaking == 0) and (.errors == 0)' "${OUT_DIR}/contracts-compat.json"
  jq -n --arg base_sha "${EDUFY_BASE_SHA}" --arg head_sha "${CANDIDATE_SHA}" \
    '{edufy_base_sha: $base_sha, edufy_head_sha: $head_sha}' > "${OUT_DIR}/compat-meta.json"

  # The P9.4 base has 227 layer violations. Deptrac exits 1 for reported violations.
  local deptrac_rc=0 deptrac_report="${OUT_DIR}/deptrac.json" block_rc=0 s
  rm -f -- "${deptrac_report}"
  run_php tools/vendor/bin/deptrac analyse --config-file=tools/deptrac/layers.yaml --no-progress --formatter=json \
    --output="${deptrac_report}" || deptrac_rc=$?
  jq -e --argjson rc "${deptrac_rc}" '.Report | .Errors == 0 and
    (.Violations | type == "number" and . == floor and . >= 0 and . <= 227 and
      (if . == 0 then $rc == 0 else $rc == 1 end))' "${deptrac_report}" || block_rc=1
  local services=(admin ai commerce community content files government identity moderation notifications platform public school student)
  prepare_runtime_vendors "${services[@]}"
  for s in "${services[@]}"; do
    if run_php tools/bin/isolation "$s" --out="${OUT_DIR}/isolation"; then
      run_php tools/tests/isolation-gate.php "${OUT_DIR}/isolation/${s}.json" || block_rc=1
    else
      block_rc=1
    fi
  done
  # Точный JSON-путь isolation (Audit B2 #43): .phpstan.scanned_php_files > 0!
  jq -e '.phpstan.errors == 0 and (.phpstan.scanned_php_files | type == "number" and . > 0)' "${OUT_DIR}/isolation/admin.json" || block_rc=1
  return "${block_rc}"
}

# --- БЛОК 3: Pre-install freshness + PG19 Clean Install/grants/matrix на edufy_clean_${TEST_RUN_ID} И in-process K1/K2 receipts на edufy_${TEST_RUN_ID}_test (Proof 1b + 3, Audit B4 #16; Audit B5 #14, #15) ---
block_3() {
  prepare_disposable_db
  local owners
  owners="$(jq -r 'select(.db.schema != null) | .id' apps/*/service.json)"
  local -a services
  mapfile -t services <<<"${owners}"
  prepare_runtime_vendors "${services[@]}"
  local clean_db="edufy_clean_${TEST_RUN_ID}"
  local proofs_db="edufy_${TEST_RUN_ID}_test"

  # Экспортируем единые пароли LOGIN-ролей на весь Блок 3
  local role_plan passwords var password
  role_plan="$(run_php tools/bin/db roles)"
  jq -e '.roles | length == 51' <<<"${role_plan}" >/dev/null
  passwords="$(run_php -r '
    $plan = json_decode(stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);
    foreach ($plan["roles"] as $role) {
      if ($role["login"]) {
        echo "EDUFY_DB_PASSWORD_", strtoupper($role["role"]), "=", bin2hex(random_bytes(18)), "\n";
      }
    }
  ' <<<"${role_plan}")"
  while IFS='=' read -r var password; do
    [[ -n "${!var:-}" ]] || export "${var}=${password}"
  done <<<"${passwords}"

  # Pre-install freshness precondition (Audit B5 #15): edufy_clean_${TEST_RUN_ID} НЕ ДОЛЖНА существовать в pg_database ДО db-clean-install.sh!
  run_php -r '
    if (str_contains(getenv("EDUFY_DB_HOST"), ";") || ! ctype_digit(getenv("EDUFY_DB_PORT"))) {
      throw new RuntimeException("Invalid PostgreSQL endpoint");
    }
    $cleanDb = $argv[1];
    $pdo = new PDO(
      "pgsql:host=".getenv("EDUFY_DB_HOST").";port=".(getenv("EDUFY_DB_PORT") ?: 5432).";dbname=postgres",
      getenv("EDUFY_DB_ADMIN_USER"),
      getenv("EDUFY_DB_ADMIN_PASSWORD"),
      [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
    );
    if ((int) $pdo->query("SHOW server_version_num")->fetchColumn() < 190000) {
      throw new RuntimeException("Clean install requires PostgreSQL 19 or newer");
    }
    $stmt = $pdo->prepare("SELECT count(*) FROM pg_database WHERE datname = ?");
    $stmt->execute([$cleanDb]);
    if ((int) $stmt->fetchColumn() !== 0) {
      fwrite(STDERR, "FAIL pre-install freshness: database {$cleanDb} already exists; refusing to reuse an already-migrated DB\n");
      exit(1);
    }
  ' "${clean_db}"

  record_clean_install_db() {
    local proof_file="$1" expected_db="$2"
    run_php -r '
      $proofFile = $argv[1];
      $expectedDb = $argv[2];
      $runId = getenv("TEST_RUN_ID");
      $pdo = new PDO(
        "pgsql:host=".getenv("EDUFY_DB_HOST").";port=".(getenv("EDUFY_DB_PORT") ?: 5432).";dbname=".$expectedDb,
        getenv("EDUFY_DB_ADMIN_USER"),
        getenv("EDUFY_DB_ADMIN_PASSWORD"),
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
      );
      $row = $pdo->query("SELECT current_database() AS database, current_setting(\x27server_version_num\x27)::int AS server_version_num, coalesce(shobj_description(d.oid, \x27pg_database\x27), \x27\x27) AS comment, c.system_identifier::text AS system_identifier FROM pg_database d CROSS JOIN pg_control_system() c WHERE d.datname = current_database()")->fetch(PDO::FETCH_ASSOC);
      $db = (string) ($row["database"] ?? "");
      $versionNum = (int) ($row["server_version_num"] ?? 0);
      $comment = (string) ($row["comment"] ?? "");
      $sysId = (string) ($row["system_identifier"] ?? "");
      $expectedComment = "edufy-test-run:" . $runId;
      if ($db !== $expectedDb || $comment !== $expectedComment || $versionNum < 190000 || ! ctype_digit($sysId)) {
        fwrite(STDERR, "FAIL db-clean-install: db={$db} (expected {$expectedDb}), comment={$comment} (expected {$expectedComment}), server_version_num={$versionNum}, system_identifier={$sysId}\n");
        exit(1);
      }
      file_put_contents($proofFile, json_encode([
        "step" => "db-clean-install",
        "database" => $db,
        "server_version_num" => $versionNum,
        "comment" => $comment,
        "system_identifier" => $sysId,
        "test_run_id" => $runId,
        "pre_install_absent" => true,
        "ok" => true,
      ], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . "\n");
    ' "${proof_file}" "${expected_db}"
  }

  # 1. Clean install (на гарантированно новой БД!), grants, matrix и PG19 RLS/catalog probes на edufy_clean_${TEST_RUN_ID}
  export EDUFY_DB_DATABASE="${clean_db}"
  run_tools bash tools/tests/db-clean-install.sh
  record_clean_install_db "${OUT_DIR}/db/clean-install-proof.json" "${clean_db}"

  run_php tools/bin/db catalog --out="${OUT_DIR}/db/catalog.json"
  run_php tools/bin/db verify --catalog="${OUT_DIR}/db/catalog.json" --out="${OUT_DIR}/db/verify.json"
  run_php tools/bin/db grants all
  run_php tools/bin/db grants commerce
  run_php tools/bin/db grants commerce
  run_php tools/bin/db matrix --out="${OUT_DIR}/db/matrix-after-2x-grants.json"
  jq -e '.ok == true and .counts.miss == 0' "${OUT_DIR}/db/matrix-after-2x-grants.json"
  run_php -r '
    $dsn = "pgsql:host=".getenv("EDUFY_DB_HOST").";port=".getenv("EDUFY_DB_PORT").";dbname=".getenv("EDUFY_DB_DATABASE");
    $admin = new PDO($dsn, getenv("EDUFY_DB_ADMIN_USER"), getenv("EDUFY_DB_ADMIN_PASSWORD"));
    $runtime = new PDO($dsn, "commerce_runtime", getenv("EDUFY_DB_PASSWORD_COMMERCE_RUNTIME"));
    $public = (int) $admin->query("SELECT count(*) FROM (
      SELECT relname FROM pg_class WHERE relnamespace=\x27public\x27::regnamespace AND starts_with(relname,\x27billium_\x27)
      UNION ALL SELECT proname FROM pg_proc WHERE pronamespace=\x27public\x27::regnamespace AND starts_with(proname,\x27billium_\x27)
      UNION ALL SELECT tgname FROM pg_trigger JOIN pg_class ON tgrelid=pg_class.oid WHERE
        relnamespace=\x27public\x27::regnamespace AND starts_with(tgname,\x27billium_\x27)
      ) leaks")->fetchColumn();
    $rls = $admin->query("SELECT count(*) AS tables, count(*) FILTER (WHERE relrowsecurity AND EXISTS
      (SELECT FROM pg_policy WHERE polrelid = c.oid)) AS protected
      FROM pg_class c WHERE c.relnamespace = \x27commerce\x27::regnamespace AND starts_with(relname,\x27billium_\x27)
      AND relkind IN (\x27r\x27,\x27p\x27)")->fetch(PDO::FETCH_ASSOC);
    if ($public !== 0 || $rls["tables"] !== 152 || $rls["protected"] !== $rls["tables"]
        || $runtime->query("SELECT current_user")->fetchColumn() !== "commerce_runtime") {
      throw new RuntimeException("Billium PostgreSQL 19 catalog/RLS or login check failed");
    }
    $denials = [];
    foreach ([
      "SELECT * FROM commerce.billium_feed_bootstrap_pin_auth WHERE false",
      "INSERT INTO commerce.billium_feed_bootstrap_pin_auth DEFAULT VALUES",
      "UPDATE commerce.billium_feed_bootstrap_pin_auth SET lease_ref=lease_ref WHERE false",
      "DELETE FROM commerce.billium_feed_bootstrap_pin_auth WHERE false",
      "UPDATE commerce.billium_invoice SET seller_ref=seller_ref WHERE false",
      "DELETE FROM commerce.billium_execution_operation WHERE false",
    ] as $sql) {
      $runtime->beginTransaction();
      try {
        $runtime->exec($sql);
        throw new RuntimeException("commerce_runtime allowed {$sql}");
      } catch (PDOException $error) {
        if ($error->getCode() !== "42501") {
          throw $error;
        }
        $denials[$sql] = $error->getCode();
      } finally {
        $runtime->rollBack();
      }
    }
    echo json_encode(["database" => $admin->query("SELECT current_database()")->fetchColumn(),
      "public_billium_objects" => $public, "rls" => $rls, "commerce_runtime_denials" => $denials],
      JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR), "\n";
  ' > "${OUT_DIR}/db/pg19-rls-probe.json"

  # 2. K1 и K2 на своей нативной БД edufy_${TEST_RUN_ID}_test (TestResourceGuard::databaseName()):
  # квитанции db-proof-k1.json и db-proof-k2.json эмитируются СТРОГО ИЗНУТРИ k1-canonical-reference.php / k2-binding.php
  # с того же PDO-соединения $admin (включая проброс -e K2_RECEIPT_OUT во внутренний Compose в k2-binding.sh:35),
  # НИКОГДА отдельным родительским соединением! (Audit B4 #16; Audit B5 #14)
  local k1_receipt="${OUT_DIR}/db/db-proof-k1.json"
  local k2_receipt="${OUT_DIR}/db/db-proof-k2.json"
  local k2_stage="" k2_target="${k2_receipt}"
  rm -f "${k1_receipt}" "${k2_receipt}"

  (unset EDUFY_DB_DATABASE && K1_RECEIPT_OUT="${k1_receipt}" run_tools bash tools/tests/k1-canonical-reference.sh)
  jq -e --arg db "${proofs_db}" --arg comment "edufy-test-run:${TEST_RUN_ID}" --arg run "${TEST_RUN_ID}" '
    .ok == true
    and .step == "k1-canonical-reference"
    and .database == $db
    and .comment == $comment
    and .test_run_id == $run
    and (.server_version_num | type == "number" and . >= 190000)
    and (.system_identifier | type == "string" and test("\\A[0-9]+\\z"))
  ' "${k1_receipt}"

  if [[ "${k2_receipt}" == /* || "${k2_receipt}" == ../* || "${k2_receipt}" == *"/../"* ]]; then
    mkdir -p "storage/hybrid/packs-int/.k2-stage"
    k2_stage="storage/hybrid/packs-int/.k2-stage/db-proof-k2-${TEST_RUN_ID}.json"
    rm -f "${k2_stage}"
    k2_target="${k2_stage}"
  fi
  (unset EDUFY_DB_DATABASE && K2_RECEIPT_OUT="${k2_target}" run_tools bash tools/tests/k2-binding.sh)
  if [[ -n "${k2_stage}" ]]; then
    mv "${k2_stage}" "${k2_receipt}"
  fi
  jq -e --arg db "${proofs_db}" --arg comment "edufy-test-run:${TEST_RUN_ID}" --arg run "${TEST_RUN_ID}" '
    .ok == true
    and .step == "k2-binding"
    and .database == $db
    and .comment == $comment
    and .test_run_id == $run
    and (.server_version_num | type == "number" and . >= 190000)
    and (.system_identifier | type == "string" and test("\\A[0-9]+\\z"))
  ' "${k2_receipt}"

  # 3. Proof 3: зашифрованный lifecycle файла в Vaulter под реальной ролью files_runtime + 402-ФЗ legal hold на edufy_clean_${TEST_RUN_ID}
  export EDUFY_DB_DATABASE="${clean_db}"
  local probe_rc=0
  run_php tools/tests/packs-int-vaulter-runtime-probe.php --out="${OUT_DIR}/db/vaulter-probe.json" || probe_rc=$?
  printf '%s\n' "${probe_rc}" > "${OUT_DIR}/db/vaulter-probe.exit"
  [[ "${probe_rc}" -eq 0 ]]
  jq -e --arg db "${clean_db}" '.ok == true and .encrypted == true and .hold_blocked_delete == true and .database == $db' \
    "${OUT_DIR}/db/vaulter-probe.json"

  bash tools/tests/compose-prod-hardening.sh
  configure_tools_user
  tools/bin/suite community Messenger integration --filter=ReverbRealtimeAndChannelAuthTest \
    > "${OUT_DIR}/matrix/reverb-live.log" 2>&1
}

# --- БЛОК 4: Финансовый Crash-Recovery Replay Drill (Proof 2: реальные Agelto + Tariffler + Billium) ---
block_4() {
  prepare_disposable_db
  prepare_runtime_vendors commerce
  [[ "$(git -C "${agelto_path}" rev-parse HEAD)" == "${AGELTO_BASE_SHA}" ]] || { echo 'Agelto HEAD differs from preflight' >&2; return 1; }
  # Load the committed Agelto classes even when the tools image has no Git executable.
  local archive
  archive="$(mktemp "${OUT_DIR}/matrix/agelto.XXXXXXXX.zip")"
  git -C "${agelto_path}" archive --format=zip --output="$(realpath "${archive}")" "${AGELTO_BASE_SHA}" app/{Dto,Enums,Services}/Llm
  local drill_rc=0
  run_php tools/tests/packs-int-crash-recovery-drill.php --agelto-archive="${archive}" --out="${OUT_DIR}/matrix/crash-recovery-drill.json" || drill_rc=$?
  rm -f -- "${archive}"
  printf '%s\n' "${drill_rc}" > "${OUT_DIR}/matrix/crash-recovery-drill.exit"
  [[ "${drill_rc}" -eq 0 ]]
  jq -e '.ok == true and .agelto_parity == true and .tariffler_replay_zero_double_debit == true and .billium_unknown_recovered == true' \
    "${OUT_DIR}/matrix/crash-recovery-drill.json"
}

# --- БЛОК 5: Полная матрица E2E-01..24 + S1..26 через точные директории batch-прогонов и криптографические квитанции receipt.json (Audit B4 #17) ---
block_5() {
  configure_tools_user
  rm -rf "${OUT_DIR}/junit" && mkdir -p "${OUT_DIR}/junit"

  run_and_collect_batch() {
    local manifest="$1" target_dir="$2" log_file="$3"
    local rc=0
    tools/bin/suite --batch "${manifest}" >"${log_file}" 2>&1 || rc=$?
    if [[ "${rc}" -ne 0 ]]; then
      echo "FAIL: suite --batch ${manifest} exited ${rc} (see ${log_file})" >&2
      return "${rc}"
    fi
    local batch_json
    batch_json="$(sed -nE 's/^suite batch: passed; (storage\/hybrid\/suite\/[^[:space:]]+\/batch\.json)$/\1/p' "${log_file}" | tail -n 1)"
    if [[ -z "${batch_json}" || ! -f "${batch_json}" ]]; then
      echo "FAIL: could not parse passed batch.json path from ${log_file}" >&2
      return 1
    fi
    jq -e '.status == "passed" and .exit == 0 and (.tuples | length) > 0 and all(.tuples[]; .status == "passed")' "${batch_json}" >/dev/null
    local run_dir tuple_json
    run_dir="$(dirname "${batch_json}")"
    mkdir -p "${target_dir}"
    cp -a "${run_dir}/batch.json" "${target_dir}/batch.json"
    for tuple_json in "${run_dir}"/tuple-*.json; do
      if [[ ! -f "${tuple_json}" ]]; then
        echo "FAIL: no tuple-*.json found in ${run_dir}" >&2
        return 1
      fi
      cp -a "${tuple_json}" "${target_dir}/"
      if [[ ! -d "${tuple_json}.raw" || ! -f "${tuple_json}.raw/junit.xml" || ! -f "${tuple_json}.raw/receipt.json" ]]; then
        echo "FAIL: missing raw junit.xml or receipt.json for ${tuple_json}" >&2
        return 1
      fi
      cp -a "${tuple_json}.raw" "${target_dir}/"
    done
  }

  run_and_collect_batch \
    "plan/packs-int/examples/manifests/batch-p94-e2e.json" \
    "${OUT_DIR}/junit/batch-1" \
    "${OUT_DIR}/matrix/batch-1.log"
  run_and_collect_batch \
    "plan/packs-int/examples/manifests/batch-p94-stress.json" \
    "${OUT_DIR}/junit/batch-2" \
    "${OUT_DIR}/matrix/batch-2.log"

  local service
  prepare_disposable_db
  for service in admin student; do
    (
      unset DB_DATABASE DB_URL DATABASE_URL
      export DB_HOST="${EDUFY_DB_HOST}" DB_PORT="${EDUFY_DB_PORT}"
      export DB_USERNAME="${EDUFY_DB_ADMIN_USER:?}" DB_PASSWORD="${EDUFY_DB_ADMIN_PASSWORD:?}"
      TEST_RUN_ID="${TEST_RUN_ID:0:23}_${service}" run_php tools/bin/test service "${service}" --suite component \
        --out="${OUT_DIR}/junit/${service}-component.json"
    )
  done

  # Верификация receipt.json КАЖДОГО tuple (run_id, status==='retained', child_exit===0, sha256===hash_file('sha256', junit.xml)) + всех 50 уникальных сценариев
  run_php tools/tests/verify-packs-int-matrix.php \
    --manifest=tools/tests/packs-int-scenario-manifest.json \
    --junit-dir="${OUT_DIR}/junit" \
    --out="${OUT_DIR}/matrix-report.json"

  jq -e '
    .total_scenarios == 50
    and .e2e_total == 24 and .e2e_passed == 24
    and .security_total == 26 and .security_passed == 26
    and .zero_test_scenarios == 0
    and .missing_scenarios == 0
    and .receipts_verified > 0
    and .receipt_failures == 0
    and all(.scenarios[]; .tests_executed > 0 and .passed == true)
  ' "${OUT_DIR}/matrix-report.json"
}

# --- БЛОК 6: tools/bin/gate --full, resource-budgets и 15-репозиторный multi-repo manifest с жёсткой привязкой edufy/agelto к reviewed SHA (Audit B4 #18, #19; Audit B5 #16, #18) ---
block_6() {
  jq -e '
    ([.process_allocations[].connection_cap] | add) as $runtime
    | ($runtime + ([.additional_allocations[] | .instances * .connections_per_instance] | add)) as $total
    | .postgresql_major == 19 and .postgres_max_connections == 150
      and $total <= 121 and $total == .total_budgeted_connections
      and .unallocated_connections == (.postgres_max_connections - $total)
      and any(.process_allocations[]; .runtime == "community" and .process == "realtime" and .connection_cap >= 1)
      and any(.additional_allocations[]; .kind == "relay"
        and (.included_processes | sort) == ["billium:outbox:relay","commerz:outbox:relay","sockit:relay","vaulter:relay"]
        and .instances >= (.included_processes | length))
  ' architecture/manifests/resource-budgets.json
  configure_tools_user
  tools/bin/gate "${EDUFY_BASE_SHA}" --full
  # The collector reads Git worktrees at the host paths recorded in preflight.
  local host_php
  host_php="$(host_php_binary)"
  "${host_php}" tools/tests/collect-multi-repo-sha-manifest.php \
    --candidate-sha="${CANDIDATE_SHA}" \
    --base-sha="${EDUFY_BASE_SHA}" \
    --agelto-base-sha="${AGELTO_BASE_SHA}" \
    --out="${OUT_DIR}/multi-repo-sha-manifest.json"
  jq -e \
    --arg base_sha "${EDUFY_BASE_SHA}" \
    --arg candidate_sha "${CANDIDATE_SHA}" \
    --arg agelto_base_sha "${AGELTO_BASE_SHA}" '
    def is_sha: (type == "string") and (length == 40) and test("\\A[0-9a-f]{40}\\z");
    def expected_names: [
      "agelto",
      "billium",
      "chatom",
      "commerz",
      "controllm",
      "edufy",
      "packman",
      "sockit",
      "tariffler",
      "tenant",
      "vaulter",
      "vaulter-ai",
      "vaulter-collaboration",
      "vaulter-editor-pro",
      "vaulter-sheets"
    ];
    ($base_sha | is_sha)
    and ($candidate_sha | is_sha)
    and ($agelto_base_sha | is_sha)
    and (.repositories | type == "array")
    and (.repositories | length) == 15
    and (([.repositories[].name] | sort) == expected_names)
    and all(.repositories[];
      (.dirty == false)
      and (
        if .name == "controllm" then
          has("base_sha") and (.base_sha == null) and (.created_sha | is_sha) and (.final_sha | is_sha)
        elif .name == "edufy" then
          (.base_sha | is_sha) and (.final_sha | is_sha)
          and (.base_sha == $base_sha) and (.final_sha == $candidate_sha)
        elif .name == "agelto" then
          (.base_sha | is_sha) and (.final_sha | is_sha)
          and (.base_sha == $agelto_base_sha) and (.final_sha == $agelto_base_sha)
        else
          (.base_sha | is_sha) and (.final_sha | is_sha)
        end
      )
    )
  ' "${OUT_DIR}/multi-repo-sha-manifest.json"
}

# Режим выполнения одного блока в изолированном child bash -euo pipefail (Audit B3 #1 P0 — НИКАКОГО set +e вокруг тела блока!)
if [[ "${1:-}" == "--run-block" ]]; then
  [[ "$#" == 2 ]] || { echo "Usage: --run-block <1..6>" >&2; exit 64; }
  block_num="$2"
  case "${block_num}" in
    3|4|5) own_disposable_db; "block_${block_num}" ;;
    1|2|6) "block_${block_num}" ;;
    *) echo "FAIL: invalid block number '${block_num}'" >&2; exit 64 ;;
  esac
  exit 0
fi
[[ "$#" == 0 ]] || { echo "Usage: packs-int-acceptance.sh [--run-block <1..6>]" >&2; exit 64; }
own_disposable_db

run_block() {
  local idx="$1"
  local out_file="${OUT_DIR}/block-${idx}.out"
  local err_file="${OUT_DIR}/block-${idx}.err"
  local exit_file="${OUT_DIR}/block-${idx}.exit"
  local rc=0
  bash -euo pipefail "${SCRIPT_SELF}" --run-block "${idx}" >"${out_file}" 2>"${err_file}" || rc=$?
  printf '%s\n' "${rc}" > "${exit_file}"
  if [[ "${rc}" -ne 0 ]]; then
    echo "FAIL: Block ${idx} exited with code ${rc} (see ${err_file})" >&2
  fi
  return "${rc}"
}

# Clear stale acceptance evidence while preserving other material such as context packs.
rm -f -- "${OUT_DIR}"/{summary.json,compat-meta.json,contracts-compat.json,matrix-report.json,multi-repo-sha-manifest.json} \
  "${OUT_DIR}/isolation/admin.json" "${OUT_DIR}"/db/{clean-install-proof,db-proof-k1,db-proof-k2,vaulter-probe}.json \
  "${OUT_DIR}/db/vaulter-probe.exit" "${OUT_DIR}"/matrix/crash-recovery-drill.{json,exit}
status=0
for n in 1 2 3 4 5 6; do
  run_block "${n}" || status=1
done

# Динамическая сборка summary.json из реальных block-<1..6>.exit, compat-meta.json, matrix-report.json, in-process K1/K2 receipts и строго привязанных 15 репо (ZERO хардкода 0!, Audit B3 #27; Audit B4 #16–#19; Audit B5 #14–#16, #18)
run_php -r '
  $outDir = $argv[1];
  $candidateSha = $argv[2];
  $testRunId = $argv[3];
  $edufyBaseSha = $argv[4];
  $ageltoBaseSha = $argv[5];

  $readExit = static function (string $path): int {
      if (! is_file($path)) {
          return 127;
      }
      $raw = trim((string) file_get_contents($path));
      return ctype_digit($raw) ? (int) $raw : 127;
  };
  $readJson = static function (string $path): array {
      return is_file($path) ? json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR) : [];
  };
  $isSha = static fn (mixed $v): bool => is_string($v) && strlen($v) === 40 && preg_match("/\\A[0-9a-f]{40}\\z/", $v) === 1;
  $validDbReceipt = static function (array $receipt, string $expectedStep, string $expectedDb, string $runId): bool {
      $sysId = $receipt["system_identifier"] ?? null;
      return ($receipt["ok"] ?? false) === true
          && ($receipt["step"] ?? null) === $expectedStep
          && ($receipt["database"] ?? null) === $expectedDb
          && ($receipt["comment"] ?? null) === "edufy-test-run:{$runId}"
          && ($receipt["test_run_id"] ?? null) === $runId
          && is_int($receipt["server_version_num"] ?? null)
          && ($receipt["server_version_num"] >= 190000)
          && is_string($sysId) && $sysId !== "" && ctype_digit($sysId);
  };

  $blocks = [];
  for ($i = 1; $i <= 6; $i++) {
      $blocks[] = [
          "block" => $i,
          "exit_code" => $readExit("{$outDir}/block-{$i}.exit"),
          "stdout" => "block-{$i}.out",
          "stderr" => "block-{$i}.err",
      ];
  }

  $compatMeta = $readJson("{$outDir}/compat-meta.json");
  $adminIso = $readJson("{$outDir}/isolation/admin.json");
  $cleanProof = $readJson("{$outDir}/db/clean-install-proof.json");
  $k1Proof = $readJson("{$outDir}/db/db-proof-k1.json");
  $k2Proof = $readJson("{$outDir}/db/db-proof-k2.json");
  $drill = $readJson("{$outDir}/matrix/crash-recovery-drill.json");
  $vaulter = $readJson("{$outDir}/db/vaulter-probe.json");
  $matrix = $readJson("{$outDir}/matrix-report.json");
  $repos = $readJson("{$outDir}/multi-repo-sha-manifest.json");

  $expectedCleanDb = "edufy_clean_{$testRunId}";
  $expectedProofsDb = "edufy_{$testRunId}_test";
  $cleanReceiptOk = $validDbReceipt($cleanProof, "db-clean-install", $expectedCleanDb, $testRunId)
      && (($cleanProof["pre_install_absent"] ?? false) === true);
  $k1ReceiptOk = $validDbReceipt($k1Proof, "k1-canonical-reference", $expectedProofsDb, $testRunId);
  $k2ReceiptOk = $validDbReceipt($k2Proof, "k2-binding", $expectedProofsDb, $testRunId);
  $k1Db = $k1Proof["database"] ?? null;
  $k2Db = $k2Proof["database"] ?? null;
  $proofsDb = ($k1ReceiptOk && $k2ReceiptOk && $k1Db === $k2Db) ? $k1Db : null;

  $proof1Ok = ($blocks[0]["exit_code"] === 0)
      && ($blocks[1]["exit_code"] === 0)
      && ($blocks[2]["exit_code"] === 0)
      && ((int) ($adminIso["phpstan"]["scanned_php_files"] ?? 0) > 0)
      && (($adminIso["phpstan"]["errors"] ?? null) === 0)
      && (($compatMeta["edufy_head_sha"] ?? null) === $candidateSha)
      && $cleanReceiptOk
      && $k1ReceiptOk
      && $k2ReceiptOk
      && $isSha($compatMeta["edufy_base_sha"] ?? null)
      && (($compatMeta["edufy_base_sha"] ?? null) === $edufyBaseSha);

  $proof2Exit = $readExit("{$outDir}/matrix/crash-recovery-drill.exit");
  if ($proof2Exit === 0 && (($drill["ok"] ?? false) !== true || ($drill["test_run_id"] ?? null) !== $testRunId)) {
      $proof2Exit = 1;
  }

  $proof3Exit = $readExit("{$outDir}/db/vaulter-probe.exit");
  if ($proof3Exit === 0 && (($vaulter["ok"] ?? false) !== true || ($vaulter["database"] ?? null) !== $expectedCleanDb)) {
      $proof3Exit = 1;
  }

  $expectedRepos = [
      "agelto", "billium", "chatom", "commerz", "controllm", "edufy", "packman",
      "sockit", "tariffler", "tenant", "vaulter", "vaulter-ai",
      "vaulter-collaboration", "vaulter-editor-pro", "vaulter-sheets",
  ];
  $repoList = is_array($repos["repositories"] ?? null) ? $repos["repositories"] : [];
  $seenNames = [];
  $verifiedCount = 0;
  foreach ($repoList as $repo) {
      if (! is_array($repo) || ! is_string($repo["name"] ?? null) || ($repo["dirty"] ?? true) !== false) {
          continue;
      }
      $name = $repo["name"];
      $seenNames[] = $name;
      $valid = match ($name) {
          "controllm" => array_key_exists("base_sha", $repo)
              && $repo["base_sha"] === null
              && $isSha($repo["created_sha"] ?? null)
              && $isSha($repo["final_sha"] ?? null),
          "edufy" => $isSha($repo["base_sha"] ?? null)
              && $isSha($repo["final_sha"] ?? null)
              && $repo["base_sha"] === $edufyBaseSha
              && $repo["final_sha"] === $candidateSha,
          "agelto" => $isSha($repo["base_sha"] ?? null)
              && $isSha($repo["final_sha"] ?? null)
              && $repo["base_sha"] === $ageltoBaseSha
              && $repo["final_sha"] === $ageltoBaseSha,
          default => $isSha($repo["base_sha"] ?? null) && $isSha($repo["final_sha"] ?? null),
      };
      if ($valid) {
          $verifiedCount++;
      }
  }
  sort($seenNames);
  if ($seenNames !== $expectedRepos) {
      $verifiedCount = 0;
  }

  $summary = [
      "candidate_sha" => $candidateSha,
      "edufy_base_sha" => $compatMeta["edufy_base_sha"] ?? null,
      "edufy_head_sha" => $compatMeta["edufy_head_sha"] ?? $candidateSha,
      "agelto_base_sha" => $ageltoBaseSha,
      "test_run_id" => $testRunId,
      "db_clean_install_database" => $cleanReceiptOk ? ($cleanProof["database"] ?? null) : null,
      "db_clean_install_pre_install_absent" => $cleanReceiptOk && (($cleanProof["pre_install_absent"] ?? false) === true),
      "db_proofs_database" => $proofsDb,
      "blocks" => $blocks,
      "proofs" => [
          [
              "id" => "proof_1_clean_pin_and_db_ownership",
              "exit_code" => $proof1Ok ? 0 : 1,
              "phpstan" => [
                  "scanned_php_files" => (int) ($adminIso["phpstan"]["scanned_php_files"] ?? 0),
                  "errors" => (int) ($adminIso["phpstan"]["errors"] ?? 1),
              ],
              "contracts_compat" => [
                  "base_sha" => $compatMeta["edufy_base_sha"] ?? null,
              ],
              "db_clean_install" => [
                  "database" => $cleanProof["database"] ?? null,
                  "server_version_num" => $cleanProof["server_version_num"] ?? null,
                  "comment" => $cleanProof["comment"] ?? null,
                  "system_identifier" => $cleanProof["system_identifier"] ?? null,
                  "pre_install_absent" => (bool) ($cleanProof["pre_install_absent"] ?? false),
              ],
              "k1" => [
                  "database" => $k1Db,
                  "server_version_num" => $k1Proof["server_version_num"] ?? null,
                  "comment" => $k1Proof["comment"] ?? null,
                  "system_identifier" => $k1Proof["system_identifier"] ?? null,
              ],
              "k2" => [
                  "database" => $k2Db,
                  "server_version_num" => $k2Proof["server_version_num"] ?? null,
                  "comment" => $k2Proof["comment"] ?? null,
                  "system_identifier" => $k2Proof["system_identifier"] ?? null,
              ],
          ],
          [
              "id" => "proof_2_crash_recovery_drill",
              "exit_code" => $proof2Exit,
              "artifact" => "matrix/crash-recovery-drill.json",
              "ok" => (bool) ($drill["ok"] ?? false),
          ],
          [
              "id" => "proof_3_vaulter_runtime_probe",
              "exit_code" => $proof3Exit,
              "artifact" => "db/vaulter-probe.json",
              "database" => $vaulter["database"] ?? null,
              "ok" => (bool) ($vaulter["ok"] ?? false),
          ],
      ],
      "matrix" => [
          "total_scenarios" => (int) ($matrix["total_scenarios"] ?? -1),
          "e2e_passed" => (int) ($matrix["e2e_passed"] ?? -1),
          "e2e_total" => (int) ($matrix["e2e_total"] ?? -1),
          "security_passed" => (int) ($matrix["security_passed"] ?? -1),
          "security_total" => (int) ($matrix["security_total"] ?? -1),
          "zero_test_scenarios" => (int) ($matrix["zero_test_scenarios"] ?? -1),
          "missing_scenarios" => (int) ($matrix["missing_scenarios"] ?? -1),
          "receipts_verified" => (int) ($matrix["receipts_verified"] ?? -1),
          "receipt_failures" => (int) ($matrix["receipt_failures"] ?? -1),
      ],
      "repositories_verified" => $verifiedCount,
      "repositories" => $repoList,
  ];

  file_put_contents(
      "{$outDir}/summary.json",
      json_encode($summary, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n"
  );
' "${OUT_DIR}" "${CANDIDATE_SHA}" "${TEST_RUN_ID}" "${EDUFY_BASE_SHA}" "${AGELTO_BASE_SHA}"

# Apply the task card predicate to the summary from this run.
jq -e \
  --arg candidate_sha "${CANDIDATE_SHA}" \
  --arg base_sha "${EDUFY_BASE_SHA}" \
  --arg agelto_base_sha "${AGELTO_BASE_SHA}" '
  def is_sha: (type == "string") and (length == 40) and test("\\A[0-9a-f]{40}\\z");
  def expected_names: [
    "agelto",
    "billium",
    "chatom",
    "commerz",
    "controllm",
    "edufy",
    "packman",
    "sockit",
    "tariffler",
    "tenant",
    "vaulter",
    "vaulter-ai",
    "vaulter-collaboration",
    "vaulter-editor-pro",
    "vaulter-sheets"
  ];
  ($base_sha | is_sha)
  and ($candidate_sha | is_sha)
  and ($agelto_base_sha | is_sha)
  and (.candidate_sha == $candidate_sha)
  and (.edufy_base_sha == $base_sha)
  and (.agelto_base_sha == $agelto_base_sha)
  and (.blocks | length) == 6
  and all(.blocks[]; .exit_code == 0)
  and (.proofs | length) == 3
  and all(.proofs[]; .exit_code == 0)
  and (.test_run_id | type == "string" and test("\\A[a-z][a-z0-9_]{0,31}\\z"))
  and (.db_clean_install_database == ("edufy_clean_" + .test_run_id))
  and (.db_clean_install_pre_install_absent == true)
  and (.proofs[0].db_clean_install.database == ("edufy_clean_" + .test_run_id))
  and (.proofs[0].db_clean_install.comment == ("edufy-test-run:" + .test_run_id))
  and (.proofs[0].db_clean_install.server_version_num | type == "number" and . >= 190000)
  and (.proofs[0].db_clean_install.system_identifier | type == "string" and test("\\A[0-9]+\\z"))
  and (.proofs[0].db_clean_install.pre_install_absent == true)
  and (.db_proofs_database == ("edufy_" + .test_run_id + "_test"))
  and (.proofs[0].k1.database == ("edufy_" + .test_run_id + "_test"))
  and (.proofs[0].k1.comment == ("edufy-test-run:" + .test_run_id))
  and (.proofs[0].k1.server_version_num | type == "number" and . >= 190000)
  and (.proofs[0].k1.system_identifier | type == "string" and test("\\A[0-9]+\\z"))
  and (.proofs[0].k2.database == ("edufy_" + .test_run_id + "_test"))
  and (.proofs[0].k2.comment == ("edufy-test-run:" + .test_run_id))
  and (.proofs[0].k2.server_version_num | type == "number" and . >= 190000)
  and (.proofs[0].k2.system_identifier | type == "string" and test("\\A[0-9]+\\z"))
  and (.matrix.total_scenarios == 50)
  and (.matrix.e2e_passed == 24) and (.matrix.e2e_total == 24)
  and (.matrix.security_passed == 26) and (.matrix.security_total == 26)
  and (.matrix.zero_test_scenarios == 0)
  and (.matrix.missing_scenarios == 0)
  and (.matrix.receipts_verified > 0)
  and (.matrix.receipt_failures == 0)
  and (.repositories_verified == 15)
  and (.repositories | type == "array")
  and (.repositories | length) == 15
  and (([.repositories[].name] | sort) == expected_names)
  and all(.repositories[];
    (.dirty == false)
    and (
      if .name == "controllm" then
        has("base_sha") and (.base_sha == null) and (.created_sha | is_sha) and (.final_sha | is_sha)
      elif .name == "edufy" then
        (.base_sha | is_sha) and (.final_sha | is_sha)
        and (.base_sha == $base_sha) and (.final_sha == $candidate_sha)
      elif .name == "agelto" then
        (.base_sha | is_sha) and (.final_sha | is_sha)
        and (.base_sha == $agelto_base_sha) and (.final_sha == $agelto_base_sha)
      else
        (.base_sha | is_sha) and (.final_sha | is_sha)
      end
    )
  )
' "${OUT_DIR}/summary.json" || status=1
exit "${status}"
