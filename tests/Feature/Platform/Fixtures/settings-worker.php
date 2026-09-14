<?php

declare(strict_types=1);
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Platform\Contracts\SettingsPort;
use Platform\Contracts\TenantContext;

require dirname(__DIR__, 3).'/bootstrap.php';
$app = require dirname(__DIR__, 4).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
if (! $app->environment('testing') || config('database.connections.pgsql.database') !== 'edufy_test') {
    throw new LogicException('Settings worker requires the isolated test database.');
}
[$script, $key, $level, $id, $value, $revision, $token] = $argv;
DB::select("SELECT set_config('application_name', ?, false)", ['settings-worker-'.$token]);
DB::statement("SET statement_timeout TO '10s'");
echo "READY\n";
flush();
$operation = function () use ($key, $level, $id, $value, $revision): void {
    app(SettingsPort::class)->put(key: $key, level: $level, scopeId: $id === '-' ? null : $id,
        value: (int) $value, expectedRevision: $revision === '-' ? null : (int) $revision);
};
try {
    $tenant = app(TenantContext::class);
    $level === 'school' ? $tenant->runForSchool(schoolId: $id, operation: $operation) : $tenant->runPlatform(operation: $operation);
    echo "OK\n";
} catch (ValidationException) {
    echo "CONFLICT\n";
}
