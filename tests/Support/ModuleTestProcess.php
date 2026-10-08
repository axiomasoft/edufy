<?php

declare(strict_types=1);

namespace Tests\Support;

use RuntimeException;

final class ModuleTestProcess
{
    /** @param list<string> $command */
    public static function run(array $command, string $workingDirectory, string $stdoutPath, string $stderrPath): int
    {
        $stdout = fopen($stdoutPath, 'wb');
        $stderr = fopen($stderrPath, 'wb');

        if ($stdout === false || $stderr === false) {
            throw new RuntimeException('Cannot open module runner output logs.');
        }

        $process = proc_open(
            $command,
            [STDIN, $stdout, $stderr],
            $pipes,
            $workingDirectory,
            null,
            ['bypass_shell' => true],
        );

        if (! is_resource($process)) {
            fclose($stdout);
            fclose($stderr);

            throw new RuntimeException('Cannot start module test child process.');
        }

        $exitCode = null;
        do {
            $status = proc_get_status($process);
            if (! $status['running']) {
                $exitCode = $status['exitcode'];
                break;
            }

            usleep(10000);
        } while (true);

        $closed = proc_close($process);
        fclose($stdout);
        fclose($stderr);

        if (is_int($exitCode) && $exitCode >= 0) {
            return $exitCode;
        }

        return $closed >= 0 ? $closed : 1;
    }
}
