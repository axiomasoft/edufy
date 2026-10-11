<?php

declare(strict_types=1);

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Testing\TestResourceGuard;
use Identity\Application\Users\MergeDuplicateAccounts;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Bootstrap\RegisterProviders;
use Illuminate\Support\Facades\DB;

$appRoot = getenv('EDUFY_TEST_APP');
if (! is_string($appRoot) || $appRoot === '') {
    fwrite(STDERR, "EDUFY_TEST_APP is required\n");
    exit(1);
}
require $appRoot.'/vendor/autoload.php';
$withDatabase = (getenv('EDUFY_TEST_DATABASE') ?: 'guarded') !== 'none';
TestResourceGuard::configure($appRoot, [], $withDatabase);
/** @var Application $app */
$app = require $appRoot.'/bootstrap/app.php';
$envDir = TestResourceGuard::storageRoot().'/env';
if (! is_dir($envDir)) {
    mkdir($envDir, 0o700, true);
}
if (! is_file($envDir.'/.env')) {
    touch($envDir.'/.env');
}
$app->useEnvironmentPath($envDir);
$app->loadEnvironmentFrom('.env');
$providers = getenv('EDUFY_TEST_PROVIDERS');
if (is_string($providers) && $providers !== '') {
    RegisterProviders::merge([], $providers);
}
$app->make(Kernel::class)->bootstrap();
$storage = TestResourceGuard::storageRoot();
$app->useStoragePath($storage);
$config = $app['config'];
$config->set('filesystems.default', 'testing');
foreach (['testing' => 'app/testing', 'local' => 'app/private', 'public' => 'app/public'] as $disk => $path) {
    $config->set('filesystems.disks.'.$disk, ['driver' => 'local', 'root' => $storage.'/'.$path, 'throw' => true]);
}
$owner = getenv('EDUFY_TEST_DB_OWNER');
TestResourceGuard::assertSafe($app, [], TestResourceGuard::DEFAULT_DISKS, $withDatabase, is_string($owner) && $owner !== '' ? $owner : null);

/** @var list<string> $argv */
/** @var array{mode:string,source:string,target:string,actor:string,name:string} $input */
$input = json_decode($argv[1], true, flags: JSON_THROW_ON_ERROR);
DB::statement("SET lock_timeout = '15s'");
DB::select('SELECT set_config(\'application_name\', ?, false)', [$input['name']]);
try {
    if ($input['mode'] === 'merge') {
        app(TenantContext::class)->runFor(TenantKey::platform(), fn () => app(MergeDuplicateAccounts::class)->merge($input['actor'], $input['source'], $input['target'], $input['source'].':'.$input['target'], 'concurrent confirmed duplicate'));
    } else {
        DB::connection()->getPdo()->prepare('INSERT INTO sessions (id, user_id, payload, last_activity) VALUES (?, ?, ?, ?)')->execute([$input['name'], $input['source'], '', 1]);
    }
    $status = 'ok';
} catch (DomainException|AuthorizationException) {
    $status = 'denied';
} catch (PDOException $e) {
    if (! str_contains($e->getMessage(), 'account alias forbidden')) {
        throw $e;
    }
    $status = 'denied';
}
echo json_encode(['status' => $status], JSON_THROW_ON_ERROR);
