<?php

declare(strict_types=1);

use Edufy\Testing\ServiceWorker;
use Illuminate\Support\Facades\DB;

$appRoot = getenv('EDUFY_TEST_APP');
if (! is_string($appRoot) || $appRoot === '') {
    throw new LogicException('EDUFY_TEST_APP is required.');
}
require $appRoot.'/vendor/autoload.php';
ServiceWorker::boot();
$pdo = DB::connection()->getPdo();
$statement = $pdo->prepare("SELECT set_config('application_name', ?, false)");
$statement->execute(['policy-intent-'.$argv[1]]);
$pdo->exec("SET statement_timeout = '5s'");
echo "READY\n";
flush();
if (fgets(STDIN) !== "write\n") {
    throw new RuntimeException('The test coordinator did not release the writer.');
}
try {
    // Direct owner SQL deliberately bypasses SettingsPort: the database must enforce the barrier too.
    $pdo->exec("UPDATE set_definitions SET description = 'racing writer' WHERE key = 'ntf.retention_days'");
    echo "WROTE\n";
} catch (PDOException $error) {
    echo $error->getCode().': '.$error->getMessage()."\n";
}
