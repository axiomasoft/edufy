<?php

declare(strict_types=1);

use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Outbox\CarrierScope;
use Edufy\Outbox\Relay;
use Edufy\Tools\Testing\OwnerApplications;
use Illuminate\Support\Facades\DB;

require dirname(__DIR__, 5).'/tools/testing/OwnerApplications.php';
OwnerApplications::boot('commerce');

foreach (json_decode($argv[1], true, flags: JSON_THROW_ON_ERROR) as $event) {
    $scope = $event['scope'];
    DB::table('carrier_outbox')->insert(CarrierScope::columns(new TenantKey($scope['type'], $scope['id'])) + [
        'id' => $event['event_id'], 'name' => $event['name'], 'schema_version' => $event['version'],
        'owner_module' => str_starts_with($event['name'], 'billing.') ? 'billing' : 'Marketplace',
        'actor_type' => 'system', 'payload' => json_encode($event['payload'], JSON_THROW_ON_ERROR),
        'aggregate_id' => $event['aggregate_id'], 'aggregate_revision' => $event['revision'],
        'occurred_at' => $event['occurred_at'], 'next_attempt_at' => now(), 'created_at' => now(), 'updated_at' => now(),
    ]);
}
echo json_encode(['published' => app(Relay::class)->publishPending()], JSON_THROW_ON_ERROR);
