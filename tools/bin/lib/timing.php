<?php

declare(strict_types=1);

namespace EdufyTools;

/** Append-only events. Monotonic clocks are comparable across children on the same host.
 * Durations overlap: consumers pair IDs and must never sum nested intervals as wall time.
 * Deliberately no command arguments, exception messages, environment or credentials.
 */
function timingEvent(array $event): void
{
    $file = getenv('EDUFY_TIMING_FILE');
    if (! is_string($file) || $file === '') {
        return;
    }
    $event += ['mono_ns' => hrtime(true), 'wall_unix' => microtime(true), 'pid' => getmypid(),
        'run_id' => getenv('TEST_RUN_ID') ?: null];
    if (@file_put_contents($file, json_encode($event, JSON_THROW_ON_ERROR)."\n", FILE_APPEND | LOCK_EX) === false) {
        // Instrumentation must never prevent cleanup. The runner/CLI still fails closed.
        $GLOBALS['timingFailed'] = true;
        fwrite(STDERR, "Cannot persist harness timing events\n");
    }
}

function timingStart(string $name, ?string $parent = null): string
{
    $id = bin2hex(random_bytes(8));
    timingEvent(['event' => 'start', 'id' => $id, 'name' => $name,
        'parent' => $parent ?? ($GLOBALS['timingParent'] ?? (getenv('EDUFY_TIMING_PARENT') ?: null))]);

    return $id;
}

function timingEnd(string $id, int $exit = 0, ?string $reason = null): void
{
    timingEvent(['event' => 'end', 'id' => $id, 'exit' => $exit,
        'outcome' => $exit === 0 ? 'completed' : 'failed', 'stop_reason' => $reason ?? ($exit === 0 ? null : 'nonzero-exit')]);
}

function timingSpan(string $name, callable $operation, bool $exitCode = false): mixed
{
    $parent = $GLOBALS['timingParent'] ?? (getenv('EDUFY_TIMING_PARENT') ?: null);
    $id = timingStart($name, $parent);
    $GLOBALS['timingParent'] = $id;
    try {
        $result = $operation();
        timingEnd($id, $exitCode && is_int($result) ? $result : 0);

        return $result;
    } catch (\Throwable $error) {
        timingEnd($id, 1, 'exception');
        throw $error;
    } finally {
        $GLOBALS['timingParent'] = $parent;
    }
}

/** A partial log remains useful even after SIGKILL: unmatched starts mean incomplete, never PASS. */
function timingRunner(): void
{
    $id = timingStart('runner');
    $GLOBALS['timingParent'] = $id;
    register_shutdown_function(static function () use ($id): void {
        timingEnd($id, $GLOBALS['timingExit'] ?? 1, $GLOBALS['timingReason'] ?? 'abrupt-exit');
        if ($GLOBALS['timingFailed'] ?? false) {
            exit(($GLOBALS['timingExit'] ?? 1) ?: 1);
        }
    });
}

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    if (($argv[1] ?? '') === 'start') {
        echo timingStart($argv[2], $argv[3] ?? null);
    } elseif (($argv[1] ?? '') === 'end') {
        timingEnd($argv[2], (int) $argv[3], $argv[4] ?? null);
    } else {
        exit(64);
    }
    exit(($GLOBALS['timingFailed'] ?? false) ? 1 : 0);
}
