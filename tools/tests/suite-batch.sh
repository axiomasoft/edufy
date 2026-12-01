#!/usr/bin/env bash
# Real suite/batch serializer with disposable metadata and a PATH Docker mock: no containers or project lock.
set -euo pipefail
ROOT="$(cd "$(dirname "$0")/../.." && pwd)"
mkdir -p "$ROOT/storage/hybrid"
TMP="$(mktemp -d "$ROOT/storage/hybrid/suite-batch.XXXXXX")"
trap 'rm -rf "$TMP"' EXIT
mkdir -p "$TMP/repo/tools/bin/lib" "$TMP/repo/tools/tests" "$TMP/repo/apps/school" \
  "$TMP/repo/apps/identity" "$TMP/repo/modules/school/Journal" "$TMP/repo/modules/school/SchoolOrg" "$TMP/repo/modules/identity/Identity" "$TMP/mock"
cp "$ROOT/tools/bin/suite" "$TMP/repo/tools/bin/suite"
for library in heavy-run.sh timing.php timing.sh suite-batch.php suite-network.py; do
  cp "$ROOT/tools/bin/lib/$library" "$TMP/repo/tools/bin/lib/$library"
done
printf '%s\n' '{"modules":["Journal","SchoolOrg"]}' > "$TMP/repo/apps/school/service.json"
printf '%s\n' '{"modules":["Identity"]}' > "$TMP/repo/apps/identity/service.json"
cat > "$TMP/repo/tools/bin/lib/vendor-sync.php" <<'PHP'
<?php
file_put_contents(getenv('MOCK_EVENT_LOG'), json_encode(['vendor', $argv[1], $argv[2]])."\n", FILE_APPEND);
exit(0);
PHP
cat > "$TMP/repo/tools/bin/lib/suite-preflight.php" <<'PHP'
<?php
file_put_contents(getenv('MOCK_EVENT_LOG'), json_encode(['preflight', $argv[1], $argv[2]])."\n", FILE_APPEND);
exit(0);
PHP
cat > "$TMP/repo/tools/tests/owner-fixture-apps.php" <<'PHP'
<?php
file_put_contents(getenv('MOCK_EVENT_LOG'), json_encode(['owners', $argv[1]])."\n", FILE_APPEND);
echo $argv[1] === 'school' ? 'identity' : '';
PHP
cat > "$TMP/mock/docker" <<'PHP'
#!/usr/bin/env php
<?php
$args = array_slice($argv, 1);
if (($args[0] ?? '') === 'network') {
    passthru('python3 '.escapeshellarg(getenv('MOCK_NETWORK_HELPER')).' docker '.implode(' ', array_map('escapeshellarg', $args)), $exit);
    exit($exit);
}
$vaulter = array_slice($args, 5, 2) === ['-f', 'docker/compose.suite-vaulter.yaml'];
if ($vaulter) array_splice($args, 5, 2);
if (array_slice($args, 5, 2) !== ['-f', 'docker/compose.suite-network.yaml']) exit(96);
array_splice($args, 5, 2);
if (array_slice($args, 5) === ['config', '--quiet']) exit(0);
if (!preg_match('/^[a-f0-9]{64}$/D', getenv('EDUFY_SUITE_NETWORK_ID'))) exit(95);
$networks = json_decode(file_get_contents(getenv('MOCK_NETWORK_STATE')), true, flags: JSON_THROW_ON_ERROR);
if (($networks[getenv('EDUFY_SUITE_NETWORK_ID')]['Labels']['net.edufy.test-run'] ?? '') !== getenv('TEST_RUN_ID')) exit(94);
file_put_contents(getenv('MOCK_DOCKER_LOG'), json_encode($args)."\n", FILE_APPEND);
if (array_slice($args, 0, 4) !== ['compose', '-f', 'docker/compose.tools.yaml', '-p']
    || ($args[4] ?? '') !== 'edufy-suite-'.getenv('TEST_RUN_ID')) {
    exit(99);
}
if (in_array('down', $args, true)) exit((int) getenv('MOCK_DOWN_EXIT'));
if (in_array('build', $args, true)) exit($vaulter && array_slice($args, 5) === ['--profile', 'db', 'build', 'test-vaulter'] ? 0 : 98);
if (in_array('up', $args, true)) exit((int) getenv('MOCK_UP_EXIT'));
$moduleAt = array_search('module', $args, true);
if ($moduleAt === false) exit(98);
$module = $args[$moduleAt + 1];
$suite = $args[$moduleAt + 3];
$run = null;
$out = null;
foreach ($args as $arg) {
    if (str_starts_with($arg, 'TEST_RUN_ID=')) $run = substr($arg, 12);
    if (str_starts_with($arg, '--out=')) $out = substr($arg, 6);
}
if ($run === null || $out === null) exit(97);
$index = (int) substr($run, strrpos($run, '_') + 1);
$mode = $index === 1 ? (getenv('MOCK_MODE') ?: 'pass') : 'pass';
if ($mode === 'signal') {
    posix_kill(posix_getppid(), constant('SIG'.getenv('MOCK_SIGNAL')));
    exit(0);
}
$result = ['exit' => 0, 'runner_exit' => 0, 'status' => 'passed', 'kind' => 'module', 'target' => $module,
    'service' => $module === 'Identity' ? 'identity' : 'school', 'suite' => $suite, 'run_id' => $run,
    'tests' => 2, 'passed' => 2, 'failed' => 0, 'errors' => 0, 'skipped' => 0, 'assertions' => 5];
$rc = 0;
if ($mode === 'fail-first') {
    $result = array_replace($result, ['exit' => 1, 'runner_exit' => 1, 'status' => 'failed', 'passed' => 1, 'failed' => 1]);
    $rc = 1;
} elseif ($mode === 'missing') {
    exit(0);
} elseif ($mode === 'invalid') {
    file_put_contents($out, '{invalid');
    exit(0);
} elseif ($mode === 'mismatch-status') {
    $result['status'] = 'failed';
} elseif ($mode === 'mismatch-exit') {
    $rc = 5;
} elseif ($mode === 'summary-exit') {
    $result['exit'] = 5;
} elseif ($mode === 'runner-exit') {
    $result['runner_exit'] = 5;
} elseif ($mode === 'target') {
    $result['target'] = 'WrongModule';
} elseif ($mode === 'service') {
    $result['service'] = 'wrong';
} elseif ($mode === 'suite') {
    $result['suite'] = 'wrong';
} elseif ($mode === 'run-id') {
    $result['run_id'] = 'unrelated_run';
} elseif ($mode === 'kind') {
    $result['kind'] = 'service';
} elseif ($mode === 'zero') {
    $result['tests'] = $result['passed'] = 0;
} elseif ($mode === 'skipped') {
    $result['status'] = 'skipped';
    $result['skipped'] = 1;
    $result['passed'] = 1;
} elseif ($mode === 'counts') {
    $result['failed'] = 1;
}
file_put_contents($out, json_encode($result));
exit($rc);
PHP
chmod +x "$TMP/mock/docker"
printf '%s\n' '#!/usr/bin/env bash' 'exec python3 "$MOCK_NETWORK_HELPER" ip "$@"' > "$TMP/mock/ip"
chmod +x "$TMP/mock/ip"
export PATH="$TMP/mock:$PATH" MOCK_DOCKER_LOG="$TMP/docker.jsonl" MOCK_EVENT_LOG="$TMP/events.jsonl"
export MOCK_NETWORK_HELPER="$ROOT/tools/tests/support/suite-network-mock.py" MOCK_NETWORK_STATE="$TMP/network.json"
export EDUFY_HEAVY_LOCK="$TMP/heavy.lock" EDUFY_HEAVY_LOCK_TIMEOUT=0 EDUFY_TIMING_PARENT=
export MOCK_FILTER=$'(?=owner=value)[[:space:]] named[data]\nsecond=line\n'
export MOCK_PLAN="$TMP/plan.json" MOCK_REPO="$TMP/repo"
pass=0
make_plan() {
  php -r '
    $unit = $argv[1] === "unit";
    $tuples = [["service"=>"school", "module"=>"Journal", "suite"=>$unit ? "unit" : "application", "filter"=>getenv("MOCK_FILTER")],
      ["service"=>"identity", "module"=>"Identity", "suite"=>"unit"]];
    if ($argv[1] === "vaulter") {
        $tuples[0]["module"] = "SchoolOrg";
        $tuples[0]["suite"] = $tuples[1]["suite"] = "integration";
    }
    file_put_contents(getenv("MOCK_PLAN"), json_encode($tuples));
  ' "$1"
}
run_case() {
  local name=$1 expected_exit=$2 mode=$3 plan=$4 expected_up=$5 expected_children=$6 expected_status=$7 rc=0
  shift 7
  : > "$MOCK_DOCKER_LOG"
  : > "$MOCK_EVENT_LOG"
  rm -rf "$TMP/repo/storage"
  make_plan "$plan"
  timeout --kill-after=2 10 env EDUFY_TIMING_FILE="$TMP/timing.jsonl" MOCK_MODE="$mode" "$@" \
    bash "$TMP/repo/tools/bin/suite" --batch "$MOCK_PLAN" > "$TMP/output" 2>&1 || rc=$?
  if [ "$rc" != "$expected_exit" ]; then
    printf 'FAIL %s: exit %s (want %s)\n' "$name" "$rc" "$expected_exit"
    cat "$TMP/output"
    return 1
  fi
  php -r '
    function need(bool $ok, string $message): void { if (!$ok) throw new RuntimeException($message); }
    $commands = array_map(fn($row)=>json_decode($row,true,512,JSON_THROW_ON_ERROR), file(getenv("MOCK_DOCKER_LOG"), FILE_IGNORE_NEW_LINES));
    $up = 0; $down = 0; $children = []; $project = $commands[0][4];
    foreach ($commands as $command) {
      need(array_slice($command,0,5) === ["compose","-f","docker/compose.tools.yaml","-p",$project], "one run-owned project");
      if (in_array("up",$command,true)) { $up++; need(array_slice($command,5) === ["--profile","db","up","-d","--wait","pgsql","redis"], "exact PG and Redis startup"); }
      if (in_array("down",$command,true)) { $down++; need(array_slice($command,5) === array_merge((int)$argv[2] ? ["--profile","db"] : [], ["down","-v","--remove-orphans"]), "exact run cleanup"); }
      if (in_array("module",$command,true)) $children[]=$command;
    }
    need($up === (int)$argv[2] && $down === 1 && count($children) === (int)$argv[3], "PG lifecycle/child counts");
    need(in_array("down",$commands[count($commands)-1],true), "cleanup finishes lifecycle");
    $paths = glob(getenv("MOCK_REPO")."/storage/hybrid/suite/*/batch.json");
    need(count($paths) === 1, "persisted batch result");
    $batch = json_decode(file_get_contents($paths[0]),true,512,JSON_THROW_ON_ERROR);
    need($batch["status"] === $argv[4] && $batch["exit"] === (int)$argv[1], "persisted final status/exit");
    need(count($batch["tuples"]) === 2 && $batch["tuples"][0]["filter"] === getenv("MOCK_FILTER"), "complete plan and exact multiline filter");
    need(count(array_filter($commands,fn($cmd)=>in_array("build",$cmd,true))) === ($batch["tuples"][0]["module"] === "SchoolOrg" ? 1 : 0), "build Vaulter runtime once when needed");
    $base = substr($project, strlen("edufy-suite-"));
    foreach ($children as $index=>$command) {
      $tuple = $batch["tuples"][$index]; $id=$base."_".($index+1); $unit=$tuple["suite"] === "unit";
      need($tuple["run_id"] === $id, "unique tuple run IDs");
      $expected=array_merge($unit ? [] : ["--profile","db"], ["run","--rm","--no-deps","-T","-e","TEST_RUN_ID=".$id],
        $unit ? ["tools","tools/bin/test"] : [$tuple["module"] === "SchoolOrg" ? "test-vaulter" : "test"], ["module",$tuple["module"],"--suite",$tuple["suite"]],
        $tuple["filter"] === null ? [] : ["--filter=".$tuple["filter"]], ["--out=storage/hybrid/suite/".$base."/tuple-".($index+1).".json"]);
      need(array_slice($command,5) === $expected, "fresh canonical child and exact tuple arguments");
    }
    $events=array_map(fn($row)=>json_decode($row,true),file(getenv("MOCK_EVENT_LOG"),FILE_IGNORE_NEW_LINES));
    foreach (["school","identity"] as $service) {
      need(count(array_filter($events,fn($row)=>$row === ["vendor","sync",$service])) === 1, "one vendor setup per service");
      need(count(array_filter($events,fn($row)=>$row === ["vendor","check",$service])) === 1, "one vendor verification per service");
    }
    if ((int)$argv[2] === 0) need(array_filter($events,fn($row)=>$row[0] === "owners") === [], "unit-only skips fixture preparation");
    if ($argv[4] === "passed") need(array_column($batch["tuples"],"status") === ["passed","passed"], "all tuple outcomes passed");
    if ($argv[4] === "interrupted" || (int)$argv[3] === 0) need(array_column($batch["tuples"],"status") === ["pending","pending"], "unexecuted tuples remain pending");
    if ((int)$argv[3] === 2 && $argv[5] !== "pass") need(array_column($batch["tuples"],"status") === ["failed","passed"], "failure retained while next tuple executes");
  ' "$expected_exit" "$expected_up" "$expected_children" "$expected_status" "$mode" || { cat "$TMP/output"; return 1; }
  python3 -c 'import json,os; assert list(json.load(open(os.environ["MOCK_NETWORK_STATE"])))==["f"*64]'
  pass=$((pass+1))
  printf 'PASS %s (exit %s)\n' "$name" "$rc"
}
run_case 'mixed batch shares PG/setup and preserves exact multiline filters' 0 pass mixed 1 2 passed
run_case 'Vaulter and Identity integration select their own test images' 0 pass vaulter 1 2 passed
run_case 'unit-only batch skips PostgreSQL and owner preparation' 0 pass unit 0 2 passed
for mode in fail-first missing invalid mismatch-status mismatch-exit summary-exit runner-exit target service suite run-id kind zero skipped counts; do
  run_case "fail-closed tuple $mode, next tuple still runs" 1 "$mode" mixed 1 2 failed
done
run_case 'database startup failure persists terminal batch and cleans project' 18 pass mixed 1 0 failed MOCK_UP_EXIT=18
run_case 'cleanup failure makes successful tuples fail overall' 20 pass mixed 1 2 failed MOCK_DOWN_EXIT=20
run_case 'cleanup failure preserves earlier tuple failure' 1 fail-first mixed 1 2 failed MOCK_DOWN_EXIT=20
run_case 'HUP interrupts batch before next tuple' 129 signal mixed 1 1 interrupted MOCK_SIGNAL=HUP
run_case 'INT interrupts batch before next tuple' 130 signal mixed 1 1 interrupted MOCK_SIGNAL=INT
run_case 'TERM interrupts batch before next tuple' 143 signal mixed 1 1 interrupted MOCK_SIGNAL=TERM

# Malformed plans include a valid first tuple: inspect the entire plan before any setup.
for invalid in empty object too-many bad-second unknown-field empty-filter nonstring-filter nul-filter long-filter; do
  : > "$MOCK_DOCKER_LOG"; : > "$MOCK_EVENT_LOG"
  rm -rf "$TMP/repo/storage"
  make_plan mixed
  php -r '
    $path=getenv("MOCK_PLAN"); $tuples=json_decode(file_get_contents($path),true); $case=$argv[1];
    if ($case === "empty") $tuples=[];
    elseif ($case === "object") $tuples=["tuples"=>$tuples];
    elseif ($case === "too-many") $tuples=array_fill(0,17,$tuples[0]);
    elseif ($case === "bad-second") $tuples[1]["module"]="Missing";
    elseif ($case === "unknown-field") $tuples[1]["unknown"]=true;
    elseif ($case === "empty-filter") $tuples[1]["filter"]="";
    elseif ($case === "nonstring-filter") $tuples[1]["filter"]=[];
    elseif ($case === "nul-filter") $tuples[1]["filter"]="test\0bad";
    elseif ($case === "long-filter") $tuples[1]["filter"]=str_repeat("x",8193);
    file_put_contents($path,json_encode($tuples));
  ' "$invalid"
  rc=0
  bash "$TMP/repo/tools/bin/suite" --batch "$MOCK_PLAN" > "$TMP/output" 2>&1 || rc=$?
  if [ "$rc" != 64 ] || [ -s "$MOCK_DOCKER_LOG" ] || [ -s "$MOCK_EVENT_LOG" ] || [ -d "$TMP/repo/storage" ]; then
    printf 'FAIL validation before mutations: %s (exit %s)\n' "$invalid" "$rc"
    cat "$TMP/output"
    exit 1
  fi
  pass=$((pass+1)); printf 'PASS entire plan validation before mutations: %s\n' "$invalid"
done
printf 'suite-batch: %s checks passed (mock Docker, isolated project and lock)\n' "$pass"

