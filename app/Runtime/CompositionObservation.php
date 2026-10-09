<?php

declare(strict_types=1);

namespace App\Runtime;

/** Collect actual registrations without invoking an owner business operation. */
final class CompositionObservation
{
    public static function collect(RuntimeApplication $app): array
    {
        $kernel = $app->make(\Illuminate\Contracts\Console\Kernel::class);
        $commands = array_keys($kernel->all());
        sort($commands, SORT_STRING);
        $app->make(\Illuminate\Console\Scheduling\Schedule::class);
        if ($app->composition->records('migration') !== []) {
            $app->make('migrator');
        }
        $trace = $app->compositionTrace->snapshot($app);
        $trace['commands'] = $commands;

        return [
            'schema_version' => 1,
            'runtime' => $app->selection->runtime(),
            'process' => $app->selection->process(),
            'php_version' => PHP_VERSION,
            'configuration_cached' => $app->configurationIsCached(),
            'business_ready' => false,
            'trace' => $trace,
        ];
    }
}
