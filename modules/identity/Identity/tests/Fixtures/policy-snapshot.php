<?php

declare(strict_types=1);

use Edufy\Kernel\Events\EventRegistry;
use Edufy\Outbox\PolicySnapshot;
use Edufy\Outbox\PolicySnapshotInvalidator;
use Edufy\Outbox\Relay;
use Edufy\Tools\Testing\OwnerApplications;
use Illuminate\Support\Facades\DB;

require dirname(__DIR__, 5).'/tools/testing/OwnerApplications.php';
OwnerApplications::boot('identity');
$input = json_decode($argv[1], true, flags: JSON_THROW_ON_ERROR);
$store = app(PolicySnapshot::class);
if ($input['action'] === 'seed') {
    $store->remember('platform', null, 0, ['privacy.att_retention_days' => 30], []);
    $store->remember('school', $input['school'], 0, ['identity.unrelated_key' => true], []);
    $consumed = 0;
} elseif ($input['action'] === 'consume') {
    $consumed = app(Relay::class)->sweep();
} elseif ($input['action'] === 'clear_stale') {
    // Named inbox-replay sentinel: an old-version row would be marked again if the handler were rerun.
    DB::table('carrier_policy_snapshot')->where('scope_type', 'platform')->update(['stale_revision' => null]);
    $consumed = 0;
} else {
    throw new RuntimeException('Unknown policy snapshot consumer fixture action.');
}
echo json_encode(['consumed' => $consumed, 'snapshot' => $store->lastKnown('platform', null),
    'unrelated' => $store->lastKnown('school', $input['school']),
    'inbox' => DB::table('carrier_inbox')->where('consumer_key', PolicySnapshotInvalidator::consumerKey('identity'))->get()->all(),
    'definition' => app(EventRegistry::class)->definition(PolicySnapshotInvalidator::EVENT_NAME, PolicySnapshotInvalidator::EVENT_VERSION),
    'platform_class_loaded' => class_exists('Platform\\Domain\\Events\\SettingsSnapshotChanged', false),
    'login' => DB::selectOne('SELECT session_user AS login')->login,
    'backend_pid' => DB::selectOne('SELECT pg_backend_pid() AS pid')->pid, 'transaction_level' => DB::transactionLevel()], JSON_THROW_ON_ERROR);
