<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Workspace\Live\StudentWireRelay;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final readonly class RealtimeAuthController
{
    public function __construct(private StudentWireRelay $wire) {}

    public function __invoke(Request $request): JsonResponse
    {
        $payload = $request->validate([
            'socket_id' => ['required', 'string', 'max:64', 'regex:/\A[0-9]+\.[0-9]+\z/'],
            'channel_name' => ['required', 'string', 'max:255'],
            'school_id' => ['sometimes', 'uuid'],
        ]);
        $schoolId = isset($payload['school_id']) ? strtolower($payload['school_id']) : $this->wire->selector('active', 'school');
        $reply = $this->wire->call('community.realtime.authorize_channel', [
            'tenant_key' => $schoolId === null ? 'platform:installation' : 'school:'.$schoolId,
            'socket_id' => $payload['socket_id'],
            'channel_name' => $payload['channel_name'],
        ], $schoolId);

        return response()->json($reply['body'], $reply['status']);
    }
}
