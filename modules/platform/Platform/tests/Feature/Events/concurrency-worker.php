<?php

declare(strict_types=1);

use Edufy\Kernel\Events\EventEnvelopeData;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Testing\ServiceWorker;
use Illuminate\Support\Facades\DB;
use Platform\Domain\Models\DomainEventOutbox;
use Platform\Infrastructure\Outbox\InboxDeduplicator;

$appRoot = getenv('EDUFY_TEST_APP');
if (! is_string($appRoot) || $appRoot === '') {
    fwrite(STDERR, "EDUFY_TEST_APP is required\n");
    exit(1);
}
require $appRoot.'/vendor/autoload.php';
$app = ServiceWorker::boot();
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
