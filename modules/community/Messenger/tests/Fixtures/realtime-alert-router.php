<?php

declare(strict_types=1);

use Edufy\Tools\Testing\OwnerApplications;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Messenger\Application\Realtime\SweepRealtimePublishIntents;

require dirname(__DIR__, 5).'/tools/testing/OwnerApplications.php';
OwnerApplications::boot('community');
config(json_decode((string) getenv('P82_BROADCAST_CONFIG'), true, flags: JSON_THROW_ON_ERROR));

$request = Request::capture();
$table = 'msg_realtime_publish_intents';
switch ($request->getPathInfo()) {
    case '/__p82/reset':
        DB::table($table)->delete();
        response()->json(['ready' => true])->send();
        break;
    case '/__p82/intents':
        response()->json([
            'pending' => DB::table($table)->where('status', 'pending')->count(),
            'balance' => DB::table($table)->where('payload->event_name', 'billing.balance.low')->count(),
        ])->send();
        break;
    case '/__p82/sweep':
        response()->json(['published' => app(SweepRealtimePublishIntents::class)->sweep()])->send();
        break;
    default:
        if (is_file(getenv('P82_STORAGE').'/p82-community-503')) {
            $body = $request->json()->all();
            response()->json([
                'code' => 'unavailable', 'operation_id' => $body['operation_id'], 'correlation_id' => $body['correlation_id'],
                'retryable' => true, 'outcome' => 'not_applied', 'details' => [],
            ], 503)->send();
        } else {
            app()->handleRequest($request);
        }
}
