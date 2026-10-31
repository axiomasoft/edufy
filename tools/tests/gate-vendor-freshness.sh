#!/usr/bin/env bash
# Exercise the production install_app/tools boundary in separate step-like shells.
# Fake Docker runs a deterministic Composer mirror; no vendor, database or daemon is required.
set -euo pipefail
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
mkdir -p "$ROOT/storage/hybrid"
TMP=$(mktemp -d "$ROOT/storage/hybrid/gate-vendor-freshness.XXXXXX")
trap 'rm -rf "$TMP"' EXIT
export FAKE_ROOT="$TMP/workspace" FAKE_LOG="$TMP/docker.log" FAKE_DOCKER_LOG="$TMP/docker-all.log"
export FAKE_FORBIDDEN_IO="$TMP/forbidden-io.log"
mkdir -p "$FAKE_ROOT" "$TMP/bin"
php -- "$ROOT" "$FAKE_ROOT" "$TMP/functions.sh" <<'PHP'
<?php
[$script, $root, $fixture, $functions] = $argv;
$put = static function (string $name, string $body) use ($fixture): void {
    @mkdir(dirname($fixture.'/'.$name), 0777, true);
    file_put_contents($fixture.'/'.$name, $body);
};
$source = file_get_contents($root.'/tools/bin/gate');
$start = strpos($source, 'tools() {');
$tools = substr($source, $start, strpos($source, "\ncleanup()", $start) - $start);
$start = strpos($source, 'install_app_fingerprint() {');
$install = substr($source, $start, strpos($source, "\nisolation_one()", $start) - $start);
file_put_contents($functions, $tools."\n".$install);
// Exercise the exact PHP body with observers that refuse forbidden metadata/content IO.
// A late rejection after lstat/is_file/open must fail these tests too.
$body = substr($install, strpos($install, "<?php\n") + 6);
$body = substr($body, 0, strpos($body, "\nPHP\n"));
$observer = <<<'GUARD'
<?php
namespace GateFingerprintBoundary;
use RuntimeException;
use Throwable;
function observe(string $operation, string $path): void {
    $resolved = \realpath($path);
    if (\basename($path) === '.env' || ($resolved !== false
        && (! \str_starts_with($resolved, \getcwd().'/') || \basename($resolved) === '.env'))) {
        \file_put_contents(\getenv('FAKE_FORBIDDEN_IO'), $operation.' '.$path."\n", FILE_APPEND);
        throw new RuntimeException('forbidden IO reached before guard: '.$operation);
    }
}
GUARD;
foreach (['lstat', 'is_link', 'is_file', 'is_dir', 'scandir', 'file_get_contents'] as $operation) {
    $observer .= "\n".'function '.$operation.'($path) { observe('.var_export($operation, true).', $path); return \\'.$operation.'($path); }';
}
$observer .= "\n".'function hash_update_file($hash, $path) { observe("hash_update_file", $path); return \\hash_update_file($hash, $path); }';
file_put_contents(dirname($functions).'/fingerprint-guard.php', $observer."\n".$body);
foreach (['tools/bin/gate', 'tools/bin/lib/heavy-run.sh', 'tools/bin/lib/vendor-sync.php', 'tools/bin/lib/timing.php', 'docker/compose.tools.yaml'] as $file) {
    $put($file, file_get_contents($root.'/'.$file));
}
$put('architecture/manifests/modules.json', '{}');
$packages = [];
foreach (['edufy/kernel' => 'packages/kernel', 'edufy/school-org' => 'modules/school/SchoolOrg'] as $name => $dir) {
    $put($dir.'/composer.json', json_encode(['name' => $name]));
    $put($dir.'/Source.php', '<?php // current source');
    chmod($fixture.'/'.$dir.'/Source.php', 0640);
    $packages[] = ['name' => $name, 'dist' => ['type' => 'path', 'url' => '../../'.$dir]];
}
foreach (['school', 'content'] as $app) {
    $put('apps/'.$app.'/composer.json', '{}');
    $put('apps/'.$app.'/composer.lock', json_encode(['packages' => $packages]));
    $put('apps/'.$app.'/service.json', json_encode(['id' => $app]));
    $put('apps/'.$app.'/vendor/edufy/stale.txt', 'stale across invocations');
    $put('apps/'.$app.'/vendor/axiomasoft/stale.txt', 'stale across invocations');
}
PHP
printf '%s\n' '#!/usr/bin/env php' >"$TMP/bin/docker"
printf '%s\n' '<?php' >>"$TMP/bin/docker"
printf '%s\n' "// Fake only the Docker/Composer process boundary; production gate functions remain unchanged." >>"$TMP/bin/docker"
tee -a "$TMP/bin/docker" >/dev/null <<'PHP'
$args = array_slice($argv, 1);
file_put_contents(getenv('FAKE_DOCKER_LOG'), json_encode($args)."\n", FILE_APPEND);
if (array_slice($args, 0, 2) === ['image', 'inspect']) { echo "sha256:fixed-image\n"; exit(0); }
if (($args[0] ?? '') === 'inspect') { echo "true\n"; exit(0); }
$composer = array_search('composer', $args, true);
if (($args[0] ?? '') !== 'exec' || $composer === false) { fwrite(STDERR, 'unexpected Docker command'); exit(90); }
$args = array_slice($args, $composer + 1);
if ($args[0] !== '-d' || $args[2] !== 'install' || ! in_array('--no-interaction', $args, true)) { exit(91); }
$app = getenv('FAKE_ROOT').'/'.$args[1];
$service = basename($app);
file_put_contents(getenv('FAKE_LOG'), $service."\n", FILE_APPEND);
if (is_dir($app.'/vendor/edufy') || is_dir($app.'/vendor/axiomasoft')) { exit(92); }
@mkdir($app.'/vendor/composer', 0777, true);
if (getenv('FAKE_COMPOSER_FAIL') === '1') {
    @mkdir($app.'/vendor/edufy/partial', 0777, true);
    file_put_contents($app.'/vendor/edufy/partial/file', 'partial');
    exit(42);
}
$copy = static function (string $from, string $to) use (&$copy): void {
    if (is_dir($from)) {
        @mkdir($to, 0777, true);
        foreach (scandir($from) as $name) {
            if ($name !== '.' && $name !== '..') { $copy($from.'/'.$name, $to.'/'.$name); }
        }
    } else {
        copy($from, $to);
        chmod($to, 0644); // Composer can materialize modes that differ from the source checkout.
        touch($to, filemtime($from));
    }
};
$packages = json_decode(file_get_contents($app.'/composer.lock'), true)['packages'];
foreach ($packages as $package) { $copy($app.'/'.$package['dist']['url'], $app.'/vendor/'.$package['name']); }
file_put_contents($app.'/vendor/composer/installed.json', json_encode(['packages' => $packages]));
file_put_contents($app.'/vendor/autoload.php', '<?php // deterministic autoload');
file_put_contents($app.'/vendor/composer/autoload_classmap.php', '<?php return [];');
file_put_contents($app.'/vendor/.env.example', 'vendor ships a template, not an active environment');
file_put_contents($app.'/vendor/.env.testbench', 'vendor ships a testbench template');
if (getenv('FAKE_OBSERVE_PERMISSIONS') === '1') {
    require getenv('FAKE_ROOT').'/tools/bin/lib/vendor-sync.php';
    file_put_contents(getenv('FAKE_PERMISSION_LOG'), (string) vendorCheck(getenv('FAKE_ROOT'), $service));
}
if (getenv('FAKE_MUTATE_DURING_INSTALL') === '1') {
    file_put_contents(getenv('FAKE_ROOT').'/packages/kernel/Source.php', 'changed during install');
}
echo "Composer full mirror/install $service\n";
PHP
chmod +x "$TMP/bin/docker"
export PATH="$TMP/bin:$PATH" EDUFY_TOOLS_UID=0 EDUFY_TOOLS_GID=0
pass=0
check() {
  if [ "$1" != "$2" ]; then echo "FAIL $3: got $1, want $2" >&2; exit 1; fi
  pass=$((pass+1)); echo "PASS $3"
}
count() { php -r '$lines=file($argv[1], FILE_IGNORE_NEW_LINES) ?: []; echo count(array_filter($lines, fn($line)=>$line===$argv[2]));' "$FAKE_LOG" "$1"; }
install() { # invocation directory, app, full flag (each call is a separate gate-step shell)
  bash -c 'set -uo pipefail; cd "$1"; source "$2"; OUT="$3"; full="$4"; TOOLS_KEEP=fixture-tools; DC=(docker compose -f docker/compose.tools.yaml -p fixture);
    php() {
      if [ "$1" = tools/bin/lib/vendor-sync.php ] && [ "$2" = sync ] && [ -n "${FAKE_POST_SYNC_EXIT:-}" ]; then return "$FAKE_POST_SYNC_EXIT"; fi
      command php "$@"
    }
    install_app "$5"' \
    bash "$FAKE_ROOT" "$TMP/functions.sh" "$1" "${3:-1}" "$2"
}
fails() {
  if install "$@"; then echo 'FAIL expected setup refusal' >&2; exit 1; fi
  pass=$((pass+1)); echo 'PASS setup fails closed'
}
run="$FAKE_ROOT/storage/run-one"
export FAKE_OBSERVE_PERMISSIONS=1 FAKE_PERMISSION_LOG="$TMP/raw-vendor-check"
install "$run" school
unset FAKE_OBSERVE_PERMISSIONS
check "$(<"$FAKE_PERMISSION_LOG")" 1 'fresh Composer permission mismatch fails the unchanged vendor check'
(cd "$FAKE_ROOT" && php tools/bin/lib/vendor-sync.php check school)
check "$(stat -c '%a' "$FAKE_ROOT/apps/school/vendor/edufy/kernel/Source.php")" 640 'fresh install canonical sync normalizes file modes before vendor check'
check "$(count school)" 1 'full first call actually mirrors stale vendor with Composer'
check "$(<"$FAKE_ROOT/apps/school/vendor/edufy/kernel/Source.php")" '<?php // current source' 'first install contains current source bytes'
install "$run" school
check "$(count school)" 1 'same app reuses a successful install across child shells'
install "$run" content
check "$(count content)" 1 'distinct app gets its own fresh install'
install "$run" content
check "$(count content)" 1 'distinct app then reuses only its own state'
printf '%s' '<?php // changed source' >"$FAKE_ROOT/packages/kernel/Source.php"
install "$run" school
check "$(count school)" 2 'path source content mutation invalidates reuse'
check "$(<"$FAKE_ROOT/apps/school/vendor/edufy/kernel/Source.php")" '<?php // changed source' 'reinstall mirrors changed source'
printf '%s' '<?php // changed module' >"$FAKE_ROOT/modules/school/SchoolOrg/Source.php"
install "$run" school
check "$(count school)" 3 'module source mutation invalidates reuse'
printf ' ' >>"$FAKE_ROOT/apps/school/composer.lock"
install "$run" school
check "$(count school)" 4 'lock content mutation invalidates reuse'
printf ' ' >>"$FAKE_ROOT/apps/school/composer.json"
install "$run" school
check "$(count school)" 5 'app Composer manifest mutation invalidates reuse'
printf ' ' >>"$FAKE_ROOT/packages/kernel/composer.json"
install "$run" school
check "$(count school)" 6 'package Composer manifest mutation invalidates reuse'
printf ' ' >>"$FAKE_ROOT/architecture/manifests/modules.json"
install "$run" school
check "$(count school)" 7 'workspace manifest mutation invalidates reuse'
printf ' ' >>"$FAKE_ROOT/apps/content/service.json"
install "$run" school
check "$(count school)" 8 'service manifest mutation invalidates reuse'
printf 'corrupt' >"$FAKE_ROOT/apps/school/vendor/edufy/kernel/Source.php"
install "$run" school
check "$(count school)" 9 'vendor content mutation invalidates reuse'
printf 'corrupt' >"$FAKE_ROOT/apps/school/vendor/composer/autoload_classmap.php"
install "$run" school
check "$(count school)" 10 'autoload mutation invalidates reuse'
printf ' ' >>"$FAKE_ROOT/packages/kernel/Source.php"
export FAKE_COMPOSER_FAIL=1
fails "$run" school
check "$(count school)" 11 'failed Composer install was attempted'
check "$([ -e "$run/install-app/school.sha256" ] && echo present || echo absent)" absent 'failure removes the previous reuse record'
fails "$run" school
check "$(count school)" 12 'partial or failed install is never cached'
unset FAKE_COMPOSER_FAIL
install "$run" school
check "$(count school)" 13 'successful retry does a real install'
install "$run" school
check "$(count school)" 13 'only successful retry is reusable'
rm "$FAKE_ROOT/apps/school/vendor/autoload.php"
fails "$run" school
install "$run" school
check "$(count school)" 14 'missing vendor fails closed and next attempt reinstalls'
export FAKE_MUTATE_DURING_INSTALL=1
fails "$FAKE_ROOT/storage/during-install" school
check "$([ -e "$FAKE_ROOT/storage/during-install/install-app/school.sha256" ] && echo present || echo absent)" absent 'input mutation during install cannot produce a reuse record'
unset FAKE_MUTATE_DURING_INSTALL
install "$FAKE_ROOT/storage/next-invocation" school
check "$(count school)" 16 'independent next invocation performs another fresh install'
export EDUFY_GATE_FRESH_VENDOR=1
install "$FAKE_ROOT/storage/fresh-mode" school 0
check "$(count school)" 17 'FRESH_VENDOR intermediate mode first call uses Composer'
install "$FAKE_ROOT/storage/fresh-mode" school 0
check "$(count school)" 17 'FRESH_VENDOR same-invocation repeat may reuse'
for normalize_rc in 1 2 7 127 255; do
  export FAKE_POST_SYNC_EXIT="$normalize_rc"
  before=$(count school)
  invocation="$FAKE_ROOT/storage/normalize-failed-$normalize_rc"
  fails "$invocation" school
  check "$(count school)" "$((before+1))" "fresh sync $normalize_rc never loops back to Composer"
  check "$([ -e "$invocation/install-app/school.sha256" ] && echo present || echo absent)" absent "fresh sync $normalize_rc cannot record reusable setup"
done
unset FAKE_POST_SYNC_EXIT
# Leave a normalized app for the fingerprint boundary probes below.
install "$FAKE_ROOT/storage/after-normalize-controls" school

# Resolved-target guards: owned dummy targets only, never real secrets or environment files.
unset EDUFY_GATE_FRESH_VENDOR
probe() { # mode, expected exit, diagnostic substring, label
  local rc=0 output
  : >"$FAKE_FORBIDDEN_IO"
  (cd "$FAKE_ROOT" && php "$TMP/fingerprint-guard.php" school "$1" fixed-image) >"$TMP/probe.out" 2>&1 || rc=$?
  output=$(<"$TMP/probe.out")
  check "$rc" "$2" "$4 verdict"
  check "$([ -s "$FAKE_FORBIDDEN_IO" ] && echo reached || echo untouched)" untouched "$4 guards before stat/hash/open"
  if [ "$2" = 0 ]; then
    check "$([[ "$output" =~ ^[a-f0-9]{64}$ ]] && echo digest || echo invalid)" digest "$4 nonempty fingerprint"
    fingerprint="$output"
  else
    check "$([[ "$output" == *"$3"* ]] && echo matched || echo missing)" matched "$4 diagnostic"
  fi
}
mkdir -p "$FAKE_ROOT/apps/school/vendor/bin" "$FAKE_ROOT/guard-inputs" "$FAKE_ROOT-extra"
printf '%s' 'owned external dummy, never a credential' >"$TMP/outside-dummy.txt"
printf '%s' 'owned prefix-collision dummy' >"$FAKE_ROOT-extra/dummy.txt"
printf '%s' 'owned sensitive-name dummy, never loaded' >"$FAKE_ROOT/guard-inputs/.env"
ln -s ../edufy/kernel/Source.php "$FAKE_ROOT/apps/school/vendor/bin/kernel"
ln -s ../.env.example "$FAKE_ROOT/apps/school/vendor/bin/template"
probe installed 0 '' 'internal Composer bin links and shipped templates'
before="$fingerprint"
probe installed 0 '' 'unchanged internal Composer bin link'
check "$fingerprint" "$before" 'internal bin-link fingerprint is stable'
printf ' ' >>"$FAKE_ROOT/apps/school/vendor/edufy/kernel/Source.php"
probe installed 0 '' 'changed internal Composer bin target'
check "$([ "$fingerprint" != "$before" ] && echo changed || echo stale)" changed 'internal bin target bytes participate in fingerprint'
ln -s Source.php "$FAKE_ROOT/packages/kernel/InternalSource.php"
probe sources 0 '' 'internal source file link'

for mode in sources installed; do
  if [ "$mode" = sources ]; then alias="$FAKE_ROOT/packages/kernel/Boundary.php"; else alias="$FAKE_ROOT/apps/school/vendor/Boundary.php"; fi
  ln -s "$TMP/outside-dummy.txt" "$alias"
  probe "$mode" 1 'outside workspace' "$mode external file link"
  if [ "$mode" = sources ]; then
    composer_before=$(count school)
    fails "$FAKE_ROOT/storage/fresh-mode" school
    check "$(count school)" "$composer_before" 'external source link refuses before Composer'
    check "$([ -e "$FAKE_ROOT/storage/fresh-mode/install-app/school.sha256" ] && echo present || echo absent)" absent 'external source link invalidates prior reuse record'
  fi
  rm "$alias"
  ln -s "$FAKE_ROOT-extra/dummy.txt" "$alias"
  probe "$mode" 1 'outside workspace' "$mode workspace-prefix collision link"
  rm "$alias"
  ln -s "$FAKE_ROOT/guard-inputs/.env" "$alias"
  probe "$mode" 1 'environment file' "$mode differently named link to internal .env dummy"
  rm "$alias"
  ln -s "$TMP" "$alias"
  probe "$mode" 1 'outside workspace' "$mode external directory link"
  rm "$alias"
done
for entry in composer.lock service.json vendor/autoload.php vendor/composer/installed.json; do
  path="$FAKE_ROOT/apps/school/$entry"
  mv "$path" "$path.saved"
  ln -s "$TMP/outside-dummy.txt" "$path"
  if [[ "$entry" == vendor/* ]]; then mode=installed; else mode=sources; fi
  probe "$mode" 1 'outside workspace' "$entry external entry-point link"
  rm "$path"
  ln -s "$FAKE_ROOT/guard-inputs/.env" "$path"
  probe "$mode" 1 'environment file' "$entry sensitive entry-point link"
  rm "$path"
  mv "$path.saved" "$path"
done

# Ordinary mode must call the original synchronizer every time, with no new scan/cache/Docker work.
ordinary() {
  bash -c 'set -uo pipefail; cd "$1"; source "$2"; OUT="$3"; full=0; unset EDUFY_GATE_FRESH_VENDOR;
    DC=(docker compose -f docker/compose.tools.yaml -p fixture);
    post_install=0
    install_app_fingerprint() { printf "unexpected fingerprint\n" >>"$FAKE_SYNC_LOG"; return 99; }
    php() {
      [ "$1" = tools/bin/lib/vendor-sync.php ] || return 98
      printf "%s\n" "$2" >>"$FAKE_SYNC_LOG"
      case "$2" in
        sync) [ "$#" = 4 ] && [[ "$4" == *"--entrypoint composer tools -d apps/school dump-autoload -o -q" ]] || return 97
          if [ "$post_install" = 1 ]; then return "${FAKE_NORMALIZE_EXIT:-0}"; fi
          return "$FAKE_SYNC_EXIT" ;;
        mark) [ "$#" = 3 ] || return 96; post_install=1; return 0 ;;
        *) return 95 ;;
      esac
    }
    tools() { printf "composer\n" >>"$FAKE_SYNC_LOG"; return "${FAKE_TOOLS_EXIT:-0}"; }
    install_app school' bash "$FAKE_ROOT" "$TMP/functions.sh" "$TMP/ordinary-no-state"
}
export FAKE_SYNC_LOG="$TMP/sync.log" FAKE_SYNC_EXIT=0
docker_before=$(php -r 'echo count(file($argv[1]));' "$FAKE_DOCKER_LOG")
ordinary
ordinary
check "$(<"$FAKE_SYNC_LOG")" $'sync\nsync' 'ordinary unchanged repeats both call vendor-sync without fingerprint/cache'
check "$([ -e "$TMP/ordinary-no-state" ] && echo present || echo absent)" absent 'ordinary mode creates no reuse state'
check "$(php -r 'echo count(file($argv[1]));' "$FAKE_DOCKER_LOG")" "$docker_before" 'ordinary synchronized path makes no Docker calls'
export FAKE_SYNC_EXIT=1
rc=0; ordinary || rc=$?
check "$rc" 1 'ordinary sync failure remains a failure without Composer fallback'
check "$(<"$FAKE_SYNC_LOG")" $'sync\nsync\nsync' 'ordinary failure never reaches fingerprint or Composer'
export FAKE_SYNC_EXIT=2
ordinary
check "$(<"$FAKE_SYNC_LOG")" $'sync\nsync\nsync\nsync\ncomposer\nmark\nsync' 'ordinary missing-vendor fallback installs, marks and normalizes'
export FAKE_TOOLS_EXIT=42
rc=0; ordinary || rc=$?
check "$rc" 42 'ordinary Composer fallback preserves original failure status'
check "$(<"$FAKE_SYNC_LOG")" $'sync\nsync\nsync\nsync\ncomposer\nmark\nsync\nsync\ncomposer' 'ordinary failed fallback never marks an install'
rc=0
bash -c 'cd "$1"; source "$2"; full=0; unset EDUFY_GATE_FRESH_VENDOR; install_app_fingerprint school sources' bash "$FAKE_ROOT" "$TMP/functions.sh" >"$TMP/ordinary-fingerprint.log" 2>&1 || rc=$?
check "$rc" 1 'direct fingerprint calls are unavailable in ordinary mode'
check "$(php -r 'echo count(file($argv[1]));' "$FAKE_DOCKER_LOG")" "$docker_before" 'ordinary fingerprint refusal precedes Docker inspection'
for unknown in 7 127 255; do
  export FAKE_SYNC_EXIT="$unknown"
  before=$(<"$FAKE_SYNC_LOG")
  rc=0; ordinary >"$TMP/ordinary-unknown.log" 2>&1 || rc=$?
  check "$rc" "$unknown" "ordinary unknown sync exit $unknown is preserved"
  check "$(<"$FAKE_SYNC_LOG")" "$before"$'\nsync' "ordinary unknown sync exit $unknown never installs or marks"
  check "$(<"$TMP/ordinary-unknown.log")" "install_app school: unexpected vendor-sync exit $unknown" "ordinary unknown sync exit $unknown is diagnosed"
done
unset FAKE_TOOLS_EXIT
export FAKE_SYNC_EXIT=2
for normalize_rc in 1 2 7 127 255; do
  export FAKE_NORMALIZE_EXIT="$normalize_rc"
  before=$(<"$FAKE_SYNC_LOG")
  rc=0; ordinary || rc=$?
  check "$rc" "$normalize_rc" "ordinary post-install sync $normalize_rc fails"
  check "$(<"$FAKE_SYNC_LOG")" "$before"$'\nsync\ncomposer\nmark\nsync' "ordinary post-install sync $normalize_rc never reinstalls"
done
echo "gate vendor freshness: $pass pass"
