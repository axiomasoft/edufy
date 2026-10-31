<?php

declare(strict_types=1);

// Focused harness regressions: isolated files/locks and child processes, no Docker or project heavy lock.

namespace EdufyToolsTimingRegression;

use RuntimeException;

use function EdufyTools\timingEnd;
use function EdufyTools\timingSpan;
use function EdufyTools\timingStart;

$root = dirname(__DIR__, 2);
require $root.'/tools/bin/lib/timing.php';

$temporary = sys_get_temp_dir().'/edufy-harness-timing-'.bin2hex(random_bytes(8));
mkdir($temporary);
$passed = 0;
$expect = static function (bool $condition, string $name) use (&$passed): void {
    if (! $condition) {
        throw new RuntimeException('FAIL '.$name);
    }
    $passed++;
    echo 'PASS '.$name.PHP_EOL;
};
$environment = array_replace(getenv(), ['ROOT' => $root, 'TEST_RUN_ID' => 'harness_timing',
    'EDUFY_TIMING_PARENT' => '', 'EDUFY_HEAVY_LOCK' => $temporary.'/heavy.lock',
    'EDUFY_HEAVY_LOCK_TIMEOUT' => '0', 'HARNESS_TIMING_SECRET' => 'environment-secret-value']);
$events = static function (string $path): array {
    return array_map(static fn (string $row): array => json_decode($row, true, flags: JSON_THROW_ON_ERROR),
        file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES));
};
$launch = static function (array $command, array $env, bool $interactive = false) use ($temporary): array {
    $output = $temporary.'/child-'.bin2hex(random_bytes(4));
    $process = proc_open($command, [0 => ['pipe', 'r'], 1 => ['file', $output, 'w'],
        2 => ['file', $output.'.stderr', 'w']], $pipes, null, $env);
    if (! is_resource($process)) {
        throw new RuntimeException('Cannot start regression child');
    }
    if (! $interactive) {
        fclose($pipes[0]);
    }

    return [$process, $pipes, $output, hrtime(true)];
};
$finish = static function (array $child, float $limit = 5): array {
    [$process, , $output, $started] = $child;
    do {
        $status = proc_get_status($process);
        if (! $status['running']) {
            break;
        }
        if ((hrtime(true) - $started) / 1e9 > $limit) {
            proc_terminate($process, 9);
            proc_close($process);
            throw new RuntimeException('Regression child exceeded its bounded deadline');
        }
        usleep(10_000);
    } while (true);
    $closed = proc_close($process);

    return [$status['exitcode'] >= 0 ? $status['exitcode'] : $closed,
        file_get_contents($output), file_get_contents($output.'.stderr'), (hrtime(true) - $started) / 1e9];
};
$run = static fn (array $command, array $env): array => $finish($launch($command, $env));
$awaitReady = static function (array $child): void {
    for ($attempt = 0; $attempt < 200; $attempt++) {
        if (str_contains((string) file_get_contents($child[2]), 'ready')) {
            return;
        }
        usleep(10_000);
    }
    throw new RuntimeException('Regression holder did not become ready');
};
$previous = [];
foreach (['EDUFY_TIMING_FILE', 'EDUFY_TIMING_PARENT', 'TEST_RUN_ID'] as $name) {
    $previous[$name] = getenv($name);
}
$holder = null;
$interrupted = null;

try {
    $log = $temporary.'/php.jsonl';
    putenv('EDUFY_TIMING_FILE='.$log);
    putenv('EDUFY_TIMING_PARENT=');
    putenv('TEST_RUN_ID=harness_timing');
    $outer = timingStart('outer');
    $GLOBALS['timingParent'] = $outer;
    $result = timingSpan('inner', static fn (): int => timingSpan('leaf', static fn (): int => 42));
    $expect($result === 42 && $GLOBALS['timingParent'] === $outer, 'nested spans preserve return value and restore parent');
    $failure = new RuntimeException('exception-secret-value');
    try {
        timingSpan('throws', static fn () => throw $failure);
        throw new RuntimeException('Exception was swallowed');
    } catch (RuntimeException $error) {
        $expect($error === $failure && $GLOBALS['timingParent'] === $outer, 'exception identity and parent survive failed span');
    }
    $expect(timingSpan('nonzero', static fn (): int => 23, true) === 23, 'nonzero command result propagates');
    timingEnd($outer);
    $rows = $events($log);
    $starts = [];
    $ends = [];
    $last = 0;
    foreach ($rows as $row) {
        $expect(is_int($row['mono_ns']) && $row['mono_ns'] >= $last
            && is_numeric($row['wall_unix']) && $row['run_id'] === 'harness_timing', 'monotonic event and external wall coordinates');
        $last = $row['mono_ns'];
        if ($row['event'] === 'start') {
            $starts[$row['name']] = $row;
        } else {
            $ends[$row['id']] = $row;
        }
    }
    $expect($starts['inner']['parent'] === $outer && $starts['leaf']['parent'] === $starts['inner']['id'],
        'explicit event parents distinguish nested and overlapping durations');
    foreach ($starts as $start) {
        $end = $ends[$start['id']] ?? null;
        $expect($end !== null && $end['mono_ns'] >= $start['mono_ns'], 'paired nonnegative duration for '.$start['name']);
    }
    $expect($ends[$starts['throws']['id']]['stop_reason'] === 'exception'
        && $ends[$starts['throws']['id']]['outcome'] === 'failed', 'exception records failure without exception text');
    $expect($ends[$starts['nonzero']['id']]['exit'] === 23
        && $ends[$starts['nonzero']['id']]['stop_reason'] === 'nonzero-exit', 'command failure records its nonzero exit');
    $expect($ends[$outer]['mono_ns'] >= $ends[$starts['leaf']['id']]['mono_ns'], 'outer interval contains child interval, not an added duration');

    $shellLog = $temporary.'/shell.jsonl';
    $shell = 'source "$ROOT/tools/bin/lib/timing.sh"; timed outer timed inner bash -c \'exit 17\' argument-secret-value';
    [$rc] = $run(['bash', '-c', $shell], array_replace($environment, ['EDUFY_TIMING_FILE' => $shellLog]));
    $shellRows = $events($shellLog);
    $expect($rc === 17 && count($shellRows) === 4, 'shell nested command preserves nonzero exit');
    $expect($shellRows[1]['parent'] === $shellRows[0]['id']
        && $shellRows[2]['exit'] === 17 && $shellRows[3]['exit'] === 17, 'shell failure records nested parents and outcomes');
    $combined = file_get_contents($log).file_get_contents($shellLog);
    foreach (['environment-secret-value', 'argument-secret-value', 'exception-secret-value', 'HARNESS_TIMING_SECRET'] as $secret) {
        $expect(! str_contains($combined, $secret), 'timing does not capture sensitive command/environment/exception data');
    }

    $runnerLog = $temporary.'/runner.jsonl';
    [$rc] = $run([PHP_BINARY, '-r', 'require $argv[1]; EdufyTools\timingRunner(); exit(23);',
        $root.'/tools/bin/lib/timing.php'], array_replace($environment, ['EDUFY_TIMING_FILE' => $runnerLog]));
    $runnerRows = $events($runnerLog);
    $expect($rc === 23 && $runnerRows[1]['exit'] !== 0 && $runnerRows[1]['stop_reason'] === 'abrupt-exit',
        'abrupt PHP exit retains failure and stop reason');
    $interruptLog = $temporary.'/interrupt.jsonl';
    $interrupted = $launch([PHP_BINARY, '-r', 'require $argv[1]; EdufyTools\timingRunner(); EdufyTools\timingStart("blocked"); echo "ready"; fflush(STDOUT); fgets(STDIN);',
        $root.'/tools/bin/lib/timing.php'], array_replace($environment, ['EDUFY_TIMING_FILE' => $interruptLog]), true);
    $awaitReady($interrupted);
    proc_terminate($interrupted[0], 9);
    fclose($interrupted[1][0]);
    $finish($interrupted);
    $interrupted = null;
    $interruptRows = $events($interruptLog);
    $expect(count($interruptRows) === 2 && array_column($interruptRows, 'event') === ['start', 'start'],
        'interrupted unmatched starts remain incomplete and cannot represent PASS');

    // Missing telemetry must still execute cleanup, then refuse a successful harness verdict.
    $phpCleanup = <<<'PHP'
require $argv[1];
if ($argv[2] === 'deleted') mkdir(dirname(getenv('EDUFY_TIMING_FILE')));
EdufyTools\timingRunner();
if ($argv[2] === 'deleted') {
    unlink(getenv('EDUFY_TIMING_FILE'));
    rmdir(dirname(getenv('EDUFY_TIMING_FILE')));
}
EdufyTools\timingSpan('cleanup.storage', static function () use ($argv): void {
    file_put_contents($argv[3], 'cleaned');
});
EdufyTools\finish(['kind' => 'module', 'target' => 'Harness', 'suite' => 'unit',
    'status' => 'passed', 'tests' => 1, 'passed' => 1], ['out' => $argv[4]]);
PHP;
    foreach (['missing', 'deleted'] as $mode) {
        $sentinel = $temporary.'/php-cleanup-'.$mode;
        $resultPath = $temporary.'/php-result-'.$mode.'.json';
        [$rc, , $stderr] = $run([PHP_BINARY, '-r', $phpCleanup, $root.'/tools/bin/test', $mode, $sentinel, $resultPath],
            array_replace($environment, ['EDUFY_TIMING_FILE' => $temporary.'/php-'.$mode.'/events.jsonl']));
        $expect(is_file($sentinel) && file_get_contents($sentinel) === 'cleaned',
            'PHP cleanup executes with '.$mode.' timing directory');
        $failedResult = json_decode(file_get_contents($resultPath), true, flags: JSON_THROW_ON_ERROR);
        $expect($rc === 1 && $failedResult['exit'] === 1 && $failedResult['status'] === 'failed'
            && str_contains($stderr, 'Cannot persist harness timing events'),
            'PHP runner fails closed after '.$mode.' telemetry directory');
    }
    $shutdownSentinel = $temporary.'/shutdown-cleanup';
    [$rc] = $run([PHP_BINARY, '-r', <<<'PHP'
require $argv[1];
EdufyTools\timingRunner();
EdufyTools\timingSpan('cleanup.storage', static fn () => file_put_contents($argv[2], 'cleaned'));
$GLOBALS['timingExit'] = 0;
exit(0);
PHP, $root.'/tools/bin/lib/timing.php', $shutdownSentinel],
        array_replace($environment, ['EDUFY_TIMING_FILE' => $temporary.'/missing-shutdown/events.jsonl']));
    $expect($rc === 1 && is_file($shutdownSentinel), 'PHP shutdown rejects zero exit after telemetry failure and cleanup');
    [$rc] = $run([PHP_BINARY, '-r', <<<'PHP'
require $argv[1];
EdufyTools\timingRunner();
$result = EdufyTools\timingSpan('assertions', static fn (): int => 23, true);
$GLOBALS['timingExit'] = $result;
exit($result);
PHP, $root.'/tools/bin/lib/timing.php'],
        array_replace($environment, ['EDUFY_TIMING_FILE' => $temporary.'/missing-command/events.jsonl']));
    $expect($rc === 23, 'PHP telemetry failure preserves original nonzero command exit');

    $shellCleanup = <<<'BASH'
source "$ROOT/tools/bin/lib/timing.sh"
if [ "$1" = deleted ]; then
    mkdir -p "$(dirname "$EDUFY_TIMING_FILE")"
    timing_start runner >/dev/null
    rm "$EDUFY_TIMING_FILE"
    rmdir "$(dirname "$EDUFY_TIMING_FILE")"
fi
timed cleanup bash -c 'printf cleaned > "$1"; exit "$2"' _ "$2" "$3"
BASH;
    foreach (['missing', 'deleted'] as $mode) {
        foreach ([0, 23] as $commandExit) {
            $sentinel = $temporary.'/shell-cleanup-'.$mode.'-'.$commandExit;
            [$rc, , $stderr] = $run(['bash', '-c', $shellCleanup, '_', $mode, $sentinel, (string) $commandExit],
                array_replace($environment, ['EDUFY_TIMING_FILE' => $temporary.'/shell-'.$mode.'-'.$commandExit.'/events.jsonl']));
            $expect(is_file($sentinel) && file_get_contents($sentinel) === 'cleaned',
                'shell cleanup executes with '.$mode.' timing directory and command exit '.$commandExit);
            $expect($rc === ($commandExit ?: 1) && str_contains($stderr, 'Cannot persist harness timing events'),
                'shell telemetry failure fails closed and preserves original command exit '.$commandExit.' ('.$mode.')');
        }
    }

    $lockScript = 'source "$ROOT/tools/bin/lib/heavy-run.sh"; heavy_lock';
    $holder = $launch(['bash', '-c', $lockScript.' || exit $?; printf ready; read -r release'], $environment, true);
    $awaitReady($holder);
    foreach (['0', '1'] as $timeout) {
        [$rc, , $stderr, $elapsed] = $run(['bash', '-c', $lockScript], array_replace($environment,
            ['EDUFY_HEAVY_LOCK_TIMEOUT' => $timeout, 'EDUFY_HEAVY_LOCK_OWNER' => (string) proc_get_status($holder[0])['pid']]));
        $expect($rc === 75 && str_contains($stderr, 'busy') && str_contains($stderr, 'no run admitted'),
            'busy isolated heavy lock refuses after timeout '.$timeout);
        $expect(proc_get_status($holder[0])['running'], 'lock timeout '.$timeout.' preserves the unrelated holder');
        if ($timeout === '1') {
            $expect($elapsed >= 0.8 && $elapsed < 5, 'bounded lock wait is separately measurable');
        }
    }
    [$rc] = $run(['flock', '-n', $temporary.'/heavy.lock', 'true'], $environment);
    $expect($rc === 1, 'failed admission has not released holder lock');
    fwrite($holder[1][0], "release\n");
    fclose($holder[1][0]);
    $finish($holder);
    $holder = null;
    [$rc] = $run(['bash', '-c', $lockScript.' || exit $?; bash -c \'source "$ROOT/tools/bin/lib/heavy-run.sh"; heavy_lock\''], $environment);
    $expect($rc === 0, 'inherited FD200 allows nested child lock admission');
    foreach (['-1', 'invalid', '1.5'] as $timeout) {
        $invalidPath = $temporary.'/invalid-'.str_replace('.', '_', $timeout).'.lock';
        [$rc, , $stderr] = $run(['bash', '-c', $lockScript], array_replace($environment,
            ['EDUFY_HEAVY_LOCK_TIMEOUT' => $timeout, 'EDUFY_HEAVY_LOCK' => $invalidPath]));
        $expect($rc === 64 && str_contains($stderr, 'nonnegative integer') && ! file_exists($invalidPath),
            'invalid lock timeout '.$timeout.' refuses before creating lock');
    }
    echo "harness-timing: {$passed} checks passed (no Docker, isolated temporary locks)\n";
} finally {
    foreach ([$holder, $interrupted] as $child) {
        if ($child !== null && is_resource($child[0])) {
            proc_terminate($child[0], 9);
            if (is_resource($child[1][0])) {
                fclose($child[1][0]);
            }
            proc_close($child[0]);
        }
    }
    foreach ($previous as $name => $value) {
        putenv($value === false ? $name : $name.'='.$value);
    }
    unset($GLOBALS['timingParent']);
    foreach (glob($temporary.'/*') ?: [] as $file) {
        unlink($file);
    }
    rmdir($temporary);
}
