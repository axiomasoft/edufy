<?php

declare(strict_types=1);

use ContentStudio\Application\Knowledge\Publication\WithdrawKbRevision;
use Edufy\Outbox\Relay;
use Edufy\Tools\Testing\OwnerApplications;
use Illuminate\Support\Facades\DB;

require dirname(__DIR__, 5).'/tools/testing/OwnerApplications.php';
OwnerApplications::boot('content');
$input = json_decode($argv[1], true, flags: JSON_THROW_ON_ERROR);
if (isset($input['barrier'])) {
    touch($input['barrier'].'.'.getmypid());
    $deadline = microtime(true) + 15;
    while (! is_file($input['barrier'])) {
        if (microtime(true) > $deadline) {
            throw new RuntimeException('KB consumer process barrier timed out.');
        }
        usleep(10_000);
    }
}
DB::select('SELECT integration.regconsumer(?)', [WithdrawKbRevision::CONSUMER]);
$value = ($input['action'] ?? 'consume') === 'claim'
    ? DB::select('SELECT event_id::text, lease_token::text FROM integration.claimdelivery(?)', [WithdrawKbRevision::CONSUMER])
    : app(Relay::class)->consumeLocal(WithdrawKbRevision::CONSUMER, 1);
echo json_encode(['value' => $value, 'pid' => getmypid(), 'login' => DB::selectOne('SELECT session_user AS login')->login,
    'backend_pid' => DB::selectOne('SELECT pg_backend_pid() AS pid')->pid,
    'foreign_moderation_loaded' => class_exists('Moderation\Application\Boundary\PrescreenDecisions', false)], JSON_THROW_ON_ERROR);
