<?php

declare(strict_types=1);

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Platform\Application\Lifecycle\RunRetentionPurge;
use SchoolOrg\Domain\Models\School;

require dirname(__DIR__, 4).'/bootstrap.php';
$app = require dirname(__DIR__, 5).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
if (! $app->environment('testing') || config('database.connections.pgsql.database') !== 'edufy_test') {
    throw new LogicException('Retention worker requires edufy_test.');
}
[$script, $operation, $target, $value, $token] = $argv;
DB::select(query: "SELECT set_config('application_name', ?, false)", bindings: ['retention-worker-'.$token]);
DB::statement("SET statement_timeout = '4s'");
echo "READY\n";
flush();
try {
    if ($operation === 'move') {
        DB::transaction(callback: fn () => School::query()->whereKey($target)->update(['country_id' => $value, 'region_id' => null]));
        echo "MOVED\n";
    } else {
        $result = app(RunRetentionPurge::class)->execute(contour: $target);
        echo json_encode($result, JSON_THROW_ON_ERROR)."\n";
    }
} catch (Throwable $exception) {
    echo 'ERROR:'.$exception::class."\n";
}
