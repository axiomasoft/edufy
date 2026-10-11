<?php

declare(strict_types=1);

use Edufy\Kernel\Events\EventEnvelopeData;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Testing\TestResourceGuard;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Bootstrap\RegisterProviders;
use Illuminate\Support\Facades\DB;
use Platform\Domain\Models\DomainEventOutbox;
use Platform\Infrastructure\Outbox\InboxDeduplicator;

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
config()->set('database.connections.pgsql.search_path', 'platform');
DB::purge('pgsql');
$owner = getenv('EDUFY_TEST_DB_OWNER');
TestResourceGuard::assertSafe($app, [], TestResourceGuard::DEFAULT_DISKS, $withDatabase, is_string($owner) && $owner !== '' ? $owner : null);
config(['cache.default' => 'array']);

[$script, $mode, $eventId, $directory] = $argv;
DB::select("SELECT set_config('application_name', ?, false)", ['edufy-p15-'.$mode]);
$hold = function () use ($directory): void {
    file_put_contents($directory.'/ready', '1');
    $deadline = microtime(true) + 8;
    while (! is_file($directory.'/release')) {
        if (microtime(true) > $deadline) {
            throw new RuntimeException('Barrier timeout');
        }
        usleep(10000);
    }
};
app(TenantContext::class)->runFor(TenantKey::platform(), function () use ($mode, $eventId, $directory, $hold): void {
    if ($mode === 'lock') {
        DB::transaction(function () use ($eventId, $hold): void {
            DomainEventOutbox::query()->whereKey($eventId)->lockForUpdate()->firstOrFail();
            $hold();
        });

        return;
    }
    file_put_contents($directory.'/started-'.$mode, '1');
    $event = new EventEnvelopeData(eventId: $eventId, name: 'platform.fixture.created', schemaVersion: 1,
        occurredAt: new DateTimeImmutable, schoolId: null, actor: ['type' => 'system', 'id' => null], payload: []);
    app(InboxDeduplicator::class)->process(event: $event, consumerKey: 'platform.concurrent', handler: function () use ($eventId, $mode, $hold): void {
        DB::table('fixture_event_effects')->insert(['event_id' => $eventId, 'consumer' => 'concurrent']);
        if ($mode === 'first') {
            $hold();
        }
    });
});
