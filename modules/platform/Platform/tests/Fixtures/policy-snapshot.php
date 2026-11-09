<?php

declare(strict_types=1);

use Database\Seeders\SetDefinitionsSeeder;
use Edufy\Kernel\Events\EventRegistry;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Outbox\PolicySnapshotInvalidator;
use Edufy\Outbox\Relay;
use Edufy\Tools\Testing\OwnerApplications;
use Illuminate\Support\Facades\DB;
use Platform\Contracts\SettingsPort;
use Platform\Database\Seeders\SetScopeLevelsSeeder;
use Platform\Domain\Events\SettingsSnapshotChangedV1;
use Platform\Domain\Models\DomainEventOutbox;
use Platform\Infrastructure\Outbox\OutboxWriter;

require dirname(__DIR__, 5).'/tools/testing/OwnerApplications.php';
OwnerApplications::boot('platform');
$input = json_decode($argv[1], true, flags: JSON_THROW_ON_ERROR);
$result = app(TenantContext::class)->runFor(TenantKey::platform(), function () use ($input): array {
    if ($input['action'] === 'seed' || $input['action'] === 'change') {
        app(SetScopeLevelsSeeder::class)->run();
        app(SetDefinitionsSeeder::class)->run();
    }
    $legacy = null;
    if ($input['action'] === 'pin_legacy') {
        // Named historical producer: establish the original immutable v1 catalog through the real owner outbox.
        $legacy = new SettingsSnapshotChangedV1(app(TenantContext::class), app(EventRegistry::class),
            ['scope_level' => 'platform', 'revision' => 1, 'changed_keys' => ['privacy.att_retention_days']]);
        DB::transaction(fn () => app(OutboxWriter::class)->append($legacy));
    } elseif ($input['action'] === 'change') {
        app(SettingsPort::class)->put(key: $input['key'], level: 'platform', scopeId: null, value: $input['value']);
    } elseif ($input['action'] === 'relay') {
        // Named crash-before-local-publication-marker replay; integration retains the original event and recipients.
        DomainEventOutbox::query()->whereKey($input['event_id'])->update(['relayed_at' => null]);
    } elseif ($input['action'] !== 'seed') {
        throw new RuntimeException('Unknown policy snapshot producer fixture action.');
    }
    $events = DomainEventOutbox::query()->where('name', PolicySnapshotInvalidator::EVENT_NAME)
        ->where('schema_version', PolicySnapshotInvalidator::EVENT_VERSION)->orderBy('id')->get()
        ->map(static fn (DomainEventOutbox $event): array => ['id' => $event->id, 'schema_version' => $event->schema_version,
            'payload' => json_encode($event->payload, JSON_THROW_ON_ERROR)]);
    $published = $input['action'] === 'seed' ? 0 : app(Relay::class)->publishPending();

    return ['published' => $published, 'events' => $events->all(), 'legacy_event_id' => $legacy?->eventId,
        'snapshot' => $input['action'] === 'pin_legacy' ? null
            : app(SettingsPort::class)->snapshot(['privacy.att_retention_days', 'privacy.att_retention_floor_days'])];
});
echo json_encode($result + ['login' => DB::selectOne('SELECT session_user AS login')->login,
    'backend_pid' => DB::selectOne('SELECT pg_backend_pid() AS pid')->pid, 'transaction_level' => DB::transactionLevel()], JSON_THROW_ON_ERROR);
