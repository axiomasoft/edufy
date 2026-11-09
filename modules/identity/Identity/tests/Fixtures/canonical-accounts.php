<?php

declare(strict_types=1);

use Edufy\Testing\TestResourceGuard;
use Identity\Domain\Models\User;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

$root = dirname(__DIR__, 5);
require $root.'/apps/identity/vendor/autoload.php';
if (getenv('APP_ENV') !== 'testing' || getenv('DB_USERNAME') !== 'identity_runtime'
    || getenv('DB_DATABASE') !== TestResourceGuard::databaseName()) {
    throw new RuntimeException('Canonical fixtures require the run-owned Identity runtime LOGIN.');
}
$app = require $root.'/apps/identity/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
config()->set('database.connections.pgsql.search_path', 'identity');
DB::purge('pgsql');
$marker = DB::selectOne("SELECT shobj_description(oid, 'pg_database') AS marker FROM pg_database WHERE datname = current_database()")->marker;
if ($marker !== 'edufy-test-run:'.TestResourceGuard::runId()) {
    throw new RuntimeException('Canonical fixture database marker mismatch.');
}
try {
    foreach (array_slice($argv, 1) as $id) {
        User::factory()->create(['id' => $id]);
    }
} catch (Throwable $error) {
    fwrite(STDERR, $error->getMessage().PHP_EOL);
    exit(1);
}
echo 'Identity fixtures: '.count(array_slice($argv, 1)).' canonical accounts under identity_runtime'.PHP_EOL;
