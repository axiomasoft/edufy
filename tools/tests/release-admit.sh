#!/usr/bin/env bash
# Mock image admission, rollout commands and container health. Render Compose with the real CLI.
set -euo pipefail
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
cd "$ROOT"
php_bin="${EDUFY_PHP_BINARY:-php}"
tmp="$(mktemp -d)"
trap 'rm -rf "$tmp"' EXIT
export FIXTURE_DIR="$tmp" FIXTURE_DOCKER="$(command -v docker)"
export CANDIDATE_REVISION=0123456789abcdef0123456789abcdef01234567
export PREVIOUS_REVISION=76543210fedcba9876543210fedcba9876543210
export REGISTRY_BASE="base.invalid/php@sha256:$(printf '%064d' 1)"
export COMPOUND_BASE="local:sha256:$(printf '%064d' 2)|upstream:$REGISTRY_BASE"
export BUILDER_BASE="local:sha256:$(printf '%064d' 2) from $REGISTRY_BASE"
export DB_DATABASE=edufy_admission DB_USERNAME=bootstrap DB_PASSWORD=bootstrap-probe
unset COMPOSE_PROFILES
for manifest in apps/*/service.json; do
  id="${manifest#apps/}"
  id="${id%/service.json}"
  prefix="EDUFY_${id^^}"
  export "${prefix}_APP_KEY=key-$id" "${prefix}_DB_PASSWORD=password-$id"
  unset "${prefix}_IMAGE"
done
for image in FILES_EXCHANGE VAULTER_COLLAB_HUB VAULTER_SHEETS_RUNTIME VAULTER_SHEETS_REALTIME; do
  export "EDUFY_${image}_IMAGE=example.invalid/edufy/${image,,}@sha256:$(printf '%064d' 1)"
done
mkdir -p "$tmp/default-secrets"
export EDUFY_SECRETS_DIR="$tmp/default-secrets"
export REVERB_ALLOWED_ORIGINS=student.example.invalid,admin.example.invalid
export VAULTER_COLLAB_JWT_KEYS=jwt-key-probe VAULTER_COLLAB_WEBHOOK_SECRET=collab-webhook-probe

"$php_bin" /dev/stdin <<'PHP'
<?php
require 'tools/bin/lib/workspace.php';
use function EdufyTools\readJson;
use function EdufyTools\services;

$fixtures = [];
foreach (['CANDIDATE' => false, 'PREVIOUS' => true] as $name => $local) {
    $revision = getenv($name.'_REVISION');
    $images = [];
    foreach (services() as $id => $manifest) {
        $image = ($local ? '' : 'example.invalid/edufy/'.$id.'@').'sha256:'.hash('sha256', $id.$revision);
        $lock = "apps/$id/composer.lock";
        $images[$id] = $image;
        $fixtures[$image] = [$id, $revision, readJson($lock)['content-hash'], hash_file('sha256', $lock)];
    }
    file_put_contents(getenv('FIXTURE_DIR').'/'.strtolower($name).'.json', json_encode($images, JSON_THROW_ON_ERROR));
}
file_put_contents(getenv('FIXTURE_DIR').'/fixtures.json', json_encode($fixtures, JSON_THROW_ON_ERROR));
file_put_contents(getenv('FIXTURE_DIR').'/school.json', json_encode(['school' => $images['school']], JSON_THROW_ON_ERROR));
file_put_contents(getenv('FIXTURE_DIR').'/mutable.json', '{"school":"edufy/school:latest"}');
PHP

cat >"$tmp/docker-mock" <<'PHP'
#!/usr/bin/env php
<?php
$args = array_slice($argv, 1);
$fault = getenv('FAULT');
$fixture = getenv('FIXTURE_DIR');
if ($args[0] === 'compose') {
    $command = $args[5] ?? '';
    if ($command === 'ps' && str_starts_with($fault, 'doctor-') && array_slice($args, 6, 2) === ['--all', '--quiet']) {
        $service = $args[8];
        if ($service !== 'school-worker' || $fault !== 'doctor-missing') {
            echo $service."-container\n";
        }
        exit(0);
    }
    if ($fault === 'rollout-change') {
        $compose = $args[4];
        $snapshot = dirname($compose);
        $env = $snapshot.'/bundle/admitted.env';
        if ($args[1] !== '--env-file' || $args[3] !== '-f'
            || $compose !== $snapshot.'/compose.prod.yaml' || ! str_starts_with($snapshot, '/') || $snapshot === getcwd()
            || file_get_contents($compose) !== file_get_contents($fixture.'/original.compose.yaml')
            || file_get_contents('compose.prod.yaml') !== file_get_contents($fixture.'/alternate compose.yaml')
            || file_get_contents($args[2]) !== file_get_contents($fixture.'/original.env')
            || file_get_contents($env) !== file_get_contents($fixture.'/original.env')
            || file_get_contents($snapshot.'/bundle/receipt.json') !== file_get_contents($fixture.'/original.receipt.json')) {
            exit(98);
        }
        $record = $fixture.'/rollout-snapshot';
        if (! is_file($record)) {
            if ($command !== 'config' || array_slice($args, 6) !== ['--format', 'json']) {
                exit(98);
            }
            file_put_contents($record, $snapshot);
            copy($fixture.'/previous.env', getenv('ROLLOUT_ENV'));
            copy($fixture.'/previous.receipt.json', getenv('ROLLOUT_RECEIPT'));
        } elseif (file_get_contents($record) !== $snapshot || $args[2] !== $env) {
            exit(98);
        }
        file_put_contents($fixture.'/rollout-commands', implode(' ', array_slice($args, 5))."\n", FILE_APPEND);
        if (in_array($command, ['up', 'run', 'restart'], true)) {
            exit(0);
        }
    }
    $process = proc_open([getenv('FIXTURE_DOCKER'), ...$args], [STDIN, ['pipe', 'w'], STDERR], $pipes);
    $output = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    $status = proc_close($process);
    if ($status === 0 && in_array($fault, ['compose-worker', 'compose-migrator', 'compose-bff-db', 'secret-swap'], true)) {
        $config = json_decode($output, true, flags: JSON_THROW_ON_ERROR);
        switch ($fault) {
            case 'secret-swap':
                foreach ($config['services']['school-http']['volumes'] as &$volume) {
                    if ($volume['target'] === '/run/secrets/school') {
                        $volume['source'] = getenv('EDUFY_SECRETS_DIR').'/identity';
                    }
                }
                unset($volume);
                break;
            case 'compose-worker':
                $config['services']['school-worker']['image'] = $config['services']['identity-http']['image'];
                break;
            case 'compose-migrator':
                $config['services']['school-scheduler']['environment']['DB_USERNAME'] = 'school_migrator';
                break;
            case 'compose-bff-db':
                $config['services']['student-http']['environment']['DB_PASSWORD'] = 'foreign';
                break;
        }
        $output = json_encode($config, JSON_THROW_ON_ERROR);
    }
    echo $output;
    exit($status);
}
if (str_starts_with($fault, 'doctor-') && $args[0] === 'inspect' && $args[1] === '--format') {
    $state = 'running healthy';
    if ($args[3] === 'school-worker-container') {
        $state = match ($fault) {
            'doctor-stopped' => 'exited unhealthy',
            'doctor-unhealthy' => 'running unhealthy',
            'doctor-no-health' => 'running',
            'doctor-one-off' => 'one-off',
            default => $state,
        };
    }
    echo $state."\n";
    exit(0);
}
if (str_starts_with($fault, 'doctor-') && $args[0] === 'exec' && str_ends_with($args[1], '-http-container')
    && array_slice($args, 2) === ['curl', '-fsS', 'http://127.0.0.1:8080/up']) {
    exit($fault === 'doctor-http-down' ? 1 : 0);
}
$images = json_decode(file_get_contents(getenv('FIXTURE_DIR').'/fixtures.json'), true, flags: JSON_THROW_ON_ERROR);
if ($fault === 'rollout-change' && $args[0] === 'volume' && ($args[1] ?? null) === 'create') {
    exit(count($args) === 7 && str_starts_with($args[3], 'com.docker.compose.project=')
        && str_starts_with($args[5], 'com.docker.compose.volume=') ? 0 : 98);
}
if ($fault === 'rollout-change' && $args[0] === 'run' && end($args) === '/usr/local/lib/edufy/init-storage.php') {
    [$id, $revision] = $images[$args[count($args) - 2]] ?? [null, null];
    exit($revision === getenv('CANDIDATE_REVISION') && str_ends_with($args[count($args) - 3], $id.'_storage,target=/var/www/html/storage,volume-nocopy')
        ? 0 : 98);
}
if (array_slice($args, 0, 4) === ['image', 'inspect', '--format', '{{json .Config.Labels}}'] && isset($images[$args[4]])) {
    [$id, $revision, $content] = $images[$args[4]];
    $fault = $id === getenv('FAULT_SERVICE') ? getenv('FAULT') : '';
    echo json_encode([
        ...($fault === 'old-image' ? [] : ['net.edufy.runtime-secret-files' => '1']),
        'net.edufy.service' => $fault === 'swap' ? 'identity' : $id,
        'org.opencontainers.image.revision' => match ($fault) {
            'empty-revision' => '', 'unknown-revision' => 'unknown',
            'wrong-revision' => str_repeat('a', 40), 'dirty-revision' => "$revision-dirty",
            default => $revision,
        },
        'net.edufy.base-digest' => match ($fault) {
            'empty-base' => '', 'unknown-base' => 'unknown',
            'compound-base' => getenv('COMPOUND_BASE'), 'builder-base' => getenv('BUILDER_BASE'),
            default => getenv('REGISTRY_BASE'),
        },
        'net.edufy.composer-lock-hash' => $fault === 'content' ? str_repeat('a', 32) : $content,
    ], JSON_THROW_ON_ERROR);
    exit(0);
}
if (array_slice($args, 0, 6) === ['run', '--rm', '--pull=never', '--network=none', '--entrypoint', 'sha256sum']
    && isset($images[$args[6]]) && ($args[7] ?? '') === '/var/www/html/composer.lock') {
    [$id, , , $sha] = $images[$args[6]];
    $sha = $id === getenv('FAULT_SERVICE') && getenv('FAULT') === 'lock-sha' ? str_repeat('a', 64) : $sha;
    echo $sha."  /var/www/html/composer.lock\n";
    exit(0);
}
exit(99);
PHP

cat >"$tmp/image-mock" <<'PHP'
#!/usr/bin/env php
<?php
[, $command, $id, $tag, $out] = $argv;
$image = substr($tag, strlen('--tag='));
$path = substr($out, strlen('--out='));
$fixtures = json_decode(file_get_contents(getenv('FIXTURE_DIR').'/fixtures.json'), true, flags: JSON_THROW_ON_ERROR);
if ($command !== 'inventory' || ! str_starts_with($tag, '--tag=') || ! str_starts_with($out, '--out=')
    || ($fixtures[$image][0] ?? null) !== $id || file_get_contents($path) !== '') {
    exit(99);
}
$fault = $id === getenv('FAULT_SERVICE') ? getenv('FAULT') : '';
if ($fault === 'inventory-stale') {
    exit(0);
}
file_put_contents($path, json_encode([
    'ok' => $fault !== 'inventory-false',
    'package_discover' => $fault === 'discover' ? 'failed' : 'ok',
    'service' => $id,
    'image' => $fault === 'inventory-image' ? 'foreign' : $image,
], JSON_THROW_ON_ERROR));
exit($fault === 'inventory-exit' ? 1 : 0);
PHP
chmod +x "$tmp/docker-mock" "$tmp/image-mock"
export EDUFY_DOCKER_BIN="$tmp/docker-mock" EDUFY_IMAGE_TOOL="$tmp/image-mock" FAULT_SERVICE=school FAULT=

admit() {
  local manifest="$1" revision="$2" env="$3" receipt="$4"
  shift 4
  "$php_bin" tools/bin/release-admit --manifest="$tmp/$manifest.json" --expected-revision="$revision" \
    --out-env="$env" --out-receipt="$receipt" "$@"
}

admit_bundle() {
  local manifest="$1" revision="$2" bundle="$3"
  shift 3
  "$php_bin" tools/bin/release-admit --manifest="$tmp/$manifest.json" --expected-revision="$revision" \
    --out-bundle="$bundle" "$@"
}

verify() {
  "$php_bin" tools/bin/release-admit --verify-compose --env-file="$1"
}

verify_bundle() {
  local bundle="$1"
  shift
  "$php_bin" tools/bin/release-admit --verify-compose --bundle="$bundle" "$@"
}

reject() {
  local message="$1" status=0
  shift
  "$@" >"$tmp/error" 2>&1 || status=$?
  if [[ "$status" != 1 ]] || ! grep -Fq -- "$message" "$tmp/error"; then
    printf 'Expected rejection (%s), got exit %s\n' "$message" "$status" >&2
    cat "$tmp/error" >&2
    exit 1
  fi
}

assert_artifacts() {
  "$php_bin" /dev/stdin "$tmp/$1.json" "$2" "$3" "$4" <<'PHP'
<?php
require 'tools/bin/lib/workspace.php';
use function EdufyTools\readJson;
[$script, $manifest, $env, $receipt, $revision] = $argv;
$images = readJson($manifest);
$receipt = readJson($receipt);
$envBytes = file_get_contents($env);
$bindings = parse_ini_string(explode("\n", $envBytes, 3)[2], scanner_mode: INI_SCANNER_RAW);
if (count($images) !== 14 || count($bindings) !== 14 || count($receipt['services']) !== 14
    || $receipt['expected_revision'] !== $revision || ! str_ends_with($receipt['admitted_at_utc'], 'Z')) {
    throw new RuntimeException('Unexpected admission artifacts.');
}
if (hash('sha256', $envBytes) !== $receipt['env_sha256'] || ! preg_match('/^[0-9a-f]{32}$/D', $receipt['bundle_id'])) {
    throw new RuntimeException('Unexpected admission artifact hashes.');
}
unset($receipt['env_sha256']);
$receiptHash = hash('sha256', EdufyTools\encodeJson($receipt, 2));
if (! str_starts_with($envBytes, "# EDUFY_ADMIT_RECEIPT_SHA256=$receiptHash\n# EDUFY_ADMIT_BUNDLE_ID={$receipt['bundle_id']}\n")) {
    throw new RuntimeException('Unexpected admission artifact linkage.');
}
foreach ($images as $id => $image) {
    $record = $receipt['services'][$id];
    $lock = "apps/$id/composer.lock";
    if ($bindings['EDUFY_'.strtoupper($id).'_IMAGE'] !== $image || $record['digest'] !== $image
        || $record['labels']['net.edufy.service'] !== $id || $record['labels']['org.opencontainers.image.revision'] !== $revision
        || $record['lock_content_hash'] !== readJson($lock)['content-hash'] || $record['lock_sha256'] !== hash_file('sha256', $lock)
        || $record['inventory_ok'] !== true || $record['package_discover'] !== 'ok') {
        throw new RuntimeException("Invalid admission record: $id");
    }
}
PHP
}

env="$tmp/admitted.env"
receipt="$tmp/admitted.receipt.json"
admit candidate "$CANDIDATE_REVISION" "$env" "$receipt" --expected-base-digest="$REGISTRY_BASE"
assert_artifacts candidate "$env" "$receipt" "$CANDIDATE_REVISION"
verify "$env"

# A retained acceptance run links each verdict to a scenario receipt under its run directory.
mkdir -p "$tmp/acceptance/scenarios"
"$php_bin" /dev/stdin "$tmp/acceptance" <<'PHP_FIXTURE'
<?php
$dir = $argv[1];
$revision = getenv('CANDIDATE_REVISION');
$scenario = ['scenario' => 'owner wire', 'selector' => 'WireTest', 'required_binding_mode' => 'live'];
$inventory = ['contours' => [['contour' => '01', 'scenarios' => [$scenario]]]];
$test = [
    'status' => 'passed', 'tests' => 1, 'passed' => 1, 'failed' => 0, 'errors' => 0, 'skipped' => 0,
    'selector' => 'WireTest',
    'binding_mode' => 'live', 'synthetic_edges' => [],
    'receipt_binding' => [
        'git_commit' => $revision, 'input_digest_sha256' => str_repeat('a', 64),
        'junit_sha256' => str_repeat('b', 64), 'derived_by' => 'tools/bin/test',
    ],
];
$summary = [
    'completed' => true, 'exit_code' => 0, 'failed' => 0, 'head_sha' => $revision, 'scenarios' => 1,
    'verdicts' => [['contour' => '01', 'scenario' => 'owner wire', 'selector' => 'WireTest',
        'status' => 'passed', 'exit_code' => 0, 'receipt_file' => 'scenarios/live.json']],
];
$write = static function (string $path, array $data) use ($dir): void {
    file_put_contents($dir.'/'.$path, json_encode($data, JSON_THROW_ON_ERROR));
};
$write('inventory.json', $inventory);
$write('scenarios/live.json', $test);
$write('summary.json', $summary);
$write('wrong-revision.json', array_replace($summary, ['head_sha' => getenv('PREVIOUS_REVISION')]));
$missing = $test;
unset($missing['binding_mode']);
foreach ([
    'missing-mode' => $missing,
    'weak-mode' => array_replace($test, ['binding_mode' => 'double', 'synthetic_edges' => ['fake']]),
    'empty-mixed' => array_replace($test, ['binding_mode' => 'mixed']),
    'skipped-test' => array_replace($test, ['skipped' => 1]),
    'wrong-test-revision' => array_replace($test, ['receipt_binding' => array_replace($test['receipt_binding'], ['git_commit' => getenv('PREVIOUS_REVISION')])]),
] as $name => $receipt) {
    $verdict = $summary['verdicts'][0];
    unset($verdict['receipt_file']);
    $write($name.'.json', array_replace($summary, ['verdicts' => [$verdict + ['receipt' => $receipt]]]));
}
PHP_FIXTURE
admit_acceptance() {
  admit_bundle candidate "$CANDIDATE_REVISION" "$2" --acceptance-receipt="$tmp/acceptance/$1.json" \
    --acceptance-inventory="$tmp/acceptance/inventory.json"
}
admit_acceptance summary "$tmp/strict-bundle"
verify_bundle "$tmp/strict-bundle"
"$php_bin" -r '
    $evidence = json_decode(file_get_contents($argv[1]), true, flags: JSON_THROW_ON_ERROR)["acceptance_evidence"];
    exit($evidence["receipt_sha256"] === hash_file("sha256", $argv[2])
        && $evidence["revision"] === getenv("CANDIDATE_REVISION")
        && $evidence["scenarios_verified"] === 1 && $evidence["binding_modes"] === ["live" => 1] ? 0 : 1);
' "$tmp/strict-bundle/receipt.json" "$tmp/acceptance/summary.json"
reject 'missing or invalid binding_mode' admit_acceptance missing-mode "$tmp/rejected-bundle"
reject 'binding_mode=double does not satisfy required_binding_mode=live' admit_acceptance weak-mode "$tmp/rejected-bundle"
reject 'acceptance receipt revision differs' admit_acceptance wrong-revision "$tmp/rejected-bundle"
reject 'invalid synthetic_edges for binding_mode=mixed' admit_acceptance empty-mixed "$tmp/rejected-bundle"
reject 'expected passed status and zero' admit_acceptance skipped-test "$tmp/rejected-bundle"
reject 'receipt_binding.git_commit must match' admit_acceptance wrong-test-revision "$tmp/rejected-bundle"
[[ ! -e "$tmp/rejected-bundle" ]]
if [[ ! -f tools/bin/lib/image-attestations.php ]]; then
  reject 'requires tools/bin/lib/image-attestations.php' \
    admit_bundle candidate "$CANDIDATE_REVISION" "$tmp/rejected-bundle" --attestations-dir="$tmp/acceptance"
  [[ ! -e "$tmp/rejected-bundle" ]]
fi

EDUFY_SCHOOL_DB_USERNAME=school_migrator verify "$env"
FAULT=compose-worker reject 'school-worker: Compose image differs' verify "$env"
FAULT=compose-migrator reject 'school-scheduler: Compose DB_USERNAME must be school_runtime' verify "$env"
FAULT=compose-bff-db reject 'student-http: Compose BFF environment includes DB_*' verify "$env"
EDUFY_SCHOOL_IMAGE="example.invalid/unadmitted@sha256:$(printf '%064d' 99)" \
  reject 'EDUFY_SCHOOL_IMAGE conflicts' verify "$env"
COMPOSE_PROFILES=realtime reject 'unadmitted application role' verify "$env"
school_image="$("$php_bin" -r 'echo json_decode(file_get_contents($argv[1]), true)["school"];' "$tmp/candidate.json")"
sed '/^EDUFY_SCHOOL_IMAGE=/d' "$env" >"$tmp/incomplete.env"
cp "$receipt" "$tmp/incomplete.receipt.json"
EDUFY_SCHOOL_IMAGE="$school_image" reject 'admitted env does not match receipt env_sha256' verify "$tmp/incomplete.env"

bundle="$tmp/bundle"
admit_bundle candidate "$CANDIDATE_REVISION" "$bundle" --expected-base-digest="$REGISTRY_BASE"
assert_artifacts candidate "$bundle/admitted.env" "$bundle/receipt.json" "$CANDIDATE_REVISION"
verify_bundle "$bundle"
cp compose.prod.yaml "$tmp/original.compose.yaml"
verify_bundle "$bundle" --compose-file="$tmp/original.compose.yaml"
sed "s|^  image: .*EDUFY_SCHOOL_IMAGE.*$|  image: $REGISTRY_BASE|" \
  "$tmp/original.compose.yaml" >"$tmp/alternate compose.yaml"
reject 'school-http: Compose image differs from the admission receipt' \
  verify_bundle "$bundle" --compose-file="$tmp/alternate compose.yaml"
verify "$bundle/admitted.env"
cp "$bundle/admitted.env" "$tmp/bundle-original.env"
cp "$bundle/receipt.json" "$tmp/bundle-original.receipt.json"
reject 'release bundle already exists' admit_bundle previous "$PREVIOUS_REVISION" "$bundle"
reject 'output is read-only' admit school "$PREVIOUS_REVISION" "$bundle/admitted.env" "$bundle/receipt.json" --allow-partial
cmp "$bundle/admitted.env" "$tmp/bundle-original.env"
cmp "$bundle/receipt.json" "$tmp/bundle-original.receipt.json"
mkdir "$tmp/empty-bundle"
reject 'release bundle already exists' admit_bundle school "$PREVIOUS_REVISION" "$tmp/empty-bundle" --allow-partial
test -z "$(ls -A "$tmp/empty-bundle")"
FAULT=discover reject 'inventory did not qualify' \
  admit_bundle school "$PREVIOUS_REVISION" "$tmp/unqualified-bundle" --allow-partial
test ! -e "$tmp/unqualified-bundle"

mkdir "$tmp/tampered-bundle"
cp "$bundle/receipt.json" "$tmp/tampered-bundle/receipt.json"
cat "$bundle/admitted.env" >"$tmp/tampered-bundle/admitted.env"
printf '\n# extra bytes that do not change Compose interpolation\n' >>"$tmp/tampered-bundle/admitted.env"
reject 'admitted env does not match receipt env_sha256' verify_bundle "$tmp/tampered-bundle"
cat "$bundle/admitted.env" >"$tmp/tampered-bundle/admitted.env"
sed "s/$CANDIDATE_REVISION/$PREVIOUS_REVISION/" "$bundle/receipt.json" >"$tmp/tampered-bundle/receipt.new"
mv -f "$tmp/tampered-bundle/receipt.new" "$tmp/tampered-bundle/receipt.json"
reject 'admitted env does not match the receipt payload or bundle ID' verify_bundle "$tmp/tampered-bundle"

admit_bundle candidate "$CANDIDATE_REVISION" "$tmp/race-bundle" >"$tmp/race-candidate" 2>&1 & candidate_pid=$!
admit_bundle previous "$PREVIOUS_REVISION" "$tmp/race-bundle" >"$tmp/race-previous" 2>&1 & previous_pid=$!
candidate_status=0 previous_status=0
wait "$candidate_pid" || candidate_status=$?
wait "$previous_pid" || previous_status=$?
case "$candidate_status:$previous_status" in
  0:1) grep -Fq 'release bundle already exists' "$tmp/race-previous" ;;
  1:0) grep -Fq 'release bundle already exists' "$tmp/race-candidate" ;;
  *) cat "$tmp/race-candidate" "$tmp/race-previous" >&2; exit 1 ;;
esac
verify_bundle "$tmp/race-bundle"
test -z "$(find "$tmp" -maxdepth 1 -name '*.tmp.*' -print)"

bad_env="$tmp/rejected.env"
bad_receipt="$tmp/rejected.receipt.json"
reject_school() {
  local message="$1"
  shift
  reject "$message" admit school "$PREVIOUS_REVISION" "$bad_env" "$bad_receipt" --allow-partial "$@"
  test ! -e "$bad_env" && test ! -e "$bad_receipt"
}
reject 'manifest is missing services' admit school "$PREVIOUS_REVISION" "$bad_env" "$bad_receipt"
reject 'image must be pinned' admit mutable "$PREVIOUS_REVISION" "$bad_env" "$bad_receipt" --allow-partial
test ! -e "$bad_env" && test ! -e "$bad_receipt"
FAULT=swap reject_school 'net.edufy.service label mismatch'
for fault in empty-revision unknown-revision wrong-revision dirty-revision; do
  FAULT="$fault" reject_school 'org.opencontainers.image.revision'
done
for fault in empty-base unknown-base; do
  FAULT="$fault" reject_school 'net.edufy.base-digest'
done
reject_school 'net.edufy.base-digest' --expected-base-digest="sha256:$(printf '%064d' 3)"
FAULT=compound-base reject_school 'net.edufy.base-digest' --expected-base-digest="$REGISTRY_BASE"
FAULT=compound-base reject_school 'net.edufy.base-digest' --expected-base-digest="local:sha256:$(printf '%064d' 3)|upstream:$REGISTRY_BASE"
FAULT=content reject_school 'composer.lock content-hash'
FAULT=lock-sha reject_school 'composer.lock SHA-256'
for fault in inventory-false discover inventory-image; do
  FAULT="$fault" reject_school 'inventory did not qualify'
done
FAULT=inventory-stale reject_school 'inventory report is missing or invalid'
FAULT=inventory-exit reject_school 'image inventory failed (exit 1)'
FAULT=compound-base admit school "$PREVIOUS_REVISION" "$tmp/compound.env" "$tmp/compound.receipt.json" \
  --allow-partial --expected-base-digest="$COMPOUND_BASE"
FAULT=builder-base admit school "$PREVIOUS_REVISION" "$tmp/builder.env" "$tmp/builder.receipt.json" \
  --allow-partial --expected-base-digest="$BUILDER_BASE"
reject 'requires a receipt for all' verify "$tmp/compound.env"

cp "$env" "$tmp/original.env"
cp "$receipt" "$tmp/original.receipt.json"
FAULT_SERVICE=student FAULT=discover reject 'student: inventory did not qualify' \
  admit previous "$PREVIOUS_REVISION" "$env" "$receipt"
cmp "$env" "$tmp/original.env"
cmp "$receipt" "$tmp/original.receipt.json"
mkdir "$tmp/invalid-output"
reject 'output must be a regular file' admit school "$PREVIOUS_REVISION" \
  "$bad_env" "$tmp/invalid-output" --allow-partial
test ! -e "$bad_env"

admit previous "$PREVIOUS_REVISION" "$env" "$receipt"
assert_artifacts previous "$env" "$receipt" "$PREVIOUS_REVISION"
verify "$env"
cp "$env" "$tmp/previous.env"
cp "$receipt" "$tmp/previous.receipt.json"

export FIXTURE_PHP="$php_bin"
cat >"$tmp/prod-php" <<'BASH'
#!/usr/bin/env bash
set -euo pipefail
case "$1" in
  tools/bin/release-admit)
    if [[ "$FAULT" == rollout-change && "$2" == --verify-compose ]]; then
      cmp "$FIXTURE_DIR/original.compose.yaml" compose.prod.yaml
      cp "$FIXTURE_DIR/alternate compose.yaml" compose.prod.new
      mv -f compose.prod.new compose.prod.yaml
    fi
    exec "$FIXTURE_PHP" "$@"
    ;;
  tools/bin/db)
    printf '%s\n' "$*" >>"$FIXTURE_DIR/rollout-db"
    ;;
  -r)
    if [[ "$2" != *tools/bin/release-catalogs* ]]; then
      exec "$FIXTURE_PHP" "$@"
    fi
    "$FIXTURE_PHP" -r '
        $config = json_decode(stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);
        $images = json_decode(file_get_contents(getenv("FIXTURE_DIR")."/candidate.json"), true, flags: JSON_THROW_ON_ERROR);
        exit($config["services"]["platform-http"]["image"] === $images["platform"]
            && $config["services"]["notifications-http"]["image"] === $images["notifications"] ? 0 : 1);
    '
    ;;
  *) exec "$FIXTURE_PHP" "$@" ;;
esac
BASH
chmod +x "$tmp/prod-php"
production_make() {
  make --no-print-directory -f docker/Makefile PROD_PHP="$tmp/prod-php" "$@"
}

production_make prod-config RELEASE_BUNDLE="$bundle"
(
  export EDUFY_SECRET_MODE=files EDUFY_SECRETS_DIR="$tmp/operator-secrets"
  "$php_bin" tools/bin/secrets init
  production_make prod-config RELEASE_BUNDLE="$bundle"
  FAULT=secret-swap reject 'unexpected Compose secret source or target' verify_bundle "$bundle"
  FAULT=old-image FAULT_SERVICE=school admit_bundle candidate "$CANDIDATE_REVISION" "$tmp/old-images"
  reject 'school: admitted image lacks file-secret support' verify_bundle "$tmp/old-images"
  EDUFY_SECRET_MODE=env verify_bundle "$tmp/old-images"
)
# Use a temporary checkout so the root Compose replacement cannot affect other tests.
rollout="$tmp/checkout"
mkdir -p "$rollout/docker" "$rollout/tools/bin/lib" "$rollout/architecture/manifests"
cp docker/Makefile "$rollout/docker/"
cp tools/bin/compose-prod tools/bin/release-admit "$rollout/tools/bin/"
cp tools/bin/lib/workspace.php tools/bin/lib/probe-results.php "$rollout/tools/bin/lib/"
cp architecture/manifests/resource-budgets.json "$rollout/architecture/manifests/"
ln -s "$ROOT/apps" "$rollout/apps"
for target in prod-config prod-up prod-db-migrate prod-deploy-code prod-restart; do
  cp "$tmp/original.compose.yaml" "$rollout/compose.prod.yaml"
  cp "$tmp/original.env" "$env"
  cp "$tmp/original.receipt.json" "$receipt"
  rm -f "$tmp/rollout-snapshot" "$tmp/rollout-commands" "$tmp/rollout-db"
  FAULT=rollout-change ROLLOUT_ENV="$env" ROLLOUT_RECEIPT="$receipt" \
    production_make -C "$rollout" "$target" ADMITTED_ENV="$env"
  cmp "$rollout/compose.prod.yaml" "$tmp/alternate compose.yaml"
  cmp "$env" "$tmp/previous.env"
  cmp "$receipt" "$tmp/previous.receipt.json"
  test ! -e "$(cat "$tmp/rollout-snapshot")"
  case "$target" in
    prod-config) grep -Fxq 'config --format json' "$tmp/rollout-commands" ;;
    prod-up) grep -Fxq 'up -d --wait' "$tmp/rollout-commands" ;;
    prod-restart) grep -Fxq 'restart' "$tmp/rollout-commands" ;;
    prod-db-migrate|prod-deploy-code)
      grep -Fxq 'up -d --wait pgsql redis' "$tmp/rollout-commands"
      grep -Fq 'run --rm -T --no-deps platform-http php artisan db:seed' "$tmp/rollout-commands"
      grep -Fxq 'tools/bin/db migrate all' "$tmp/rollout-db"
      grep -Fxq 'tools/bin/db maintenance ai ai:ensure-partitions' "$tmp/rollout-db"
      if [[ "$target" == prod-deploy-code ]]; then
        grep -Fxq 'up -d --wait' "$tmp/rollout-commands"
      fi
      ;;
  esac
done

FAULT=doctor-healthy production_make prod-doctor RELEASE_BUNDLE="$bundle" SERVICE=school-worker
FAULT=doctor-healthy production_make prod-doctor RELEASE_BUNDLE="$bundle" SERVICE=school-scheduler
reject_doctor() {
  local message="$1" status=0
  shift
  production_make prod-doctor RELEASE_BUNDLE="$bundle" "$@" >"$tmp/doctor-error" 2>&1 || status=$?
  if [[ "$status" != 2 ]] || ! grep -Fq 'Error 1' "$tmp/doctor-error" || ! grep -Fq -- "$message" "$tmp/doctor-error"; then
    cat "$tmp/doctor-error" >&2
    exit 1
  fi
}
FAULT=doctor-unhealthy reject_doctor 'school-worker (school-worker-container) running unhealthy' SERVICE=school-worker
FAULT=doctor-unhealthy reject_doctor 'school-worker (school-worker-container) running unhealthy'
FAULT=doctor-stopped reject_doctor 'school-worker (school-worker-container) exited unhealthy' SERVICE=school-worker
FAULT=doctor-no-health reject_doctor 'school-worker (school-worker-container) missing health status' SERVICE=school-worker
FAULT=doctor-missing reject_doctor 'school-worker has no container' SERVICE=school-worker
FAULT=doctor-one-off reject_doctor 'school-worker has no container' SERVICE=school-worker
FAULT=doctor-healthy reject_doctor 'nosuch-worker is missing from Compose' SERVICE=nosuch-worker
FAULT=doctor-http-down reject_doctor 'school-http (school-http-container) /up' SERVICE=school-http
echo 'release-admit: admission, immutable bundles, exact-byte rollout, DB role checks, and prod-doctor passed'
