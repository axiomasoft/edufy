<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Auth\IdentityRelay;
use App\Workspace\Live\StudentWireRelay;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

final readonly class EntitlementsController
{
    public function __construct(private StudentWireRelay $wire, private IdentityRelay $identity) {}

    public function show(Request $request): JsonResponse
    {
        $validated = $request->validate(['school_id' => ['required', 'uuid']]);
        $schoolId = $validated['school_id'];
        try {
            $proof = $this->identity->principal($request, 'commerce');
        } catch (HttpExceptionInterface $error) {
            return response()->json(['state' => 'denied'], $error->getStatusCode());
        }

        $entitlements = $this->wire->entitlements($schoolId, $proof);
        if ($entitlements['status'] !== 200) {
            return response()->json($entitlements['body'], $entitlements['status']);
        }

        $account = $this->wire->call('commerce.credit_accounts.resolve', [
            'subject' => ['school_id' => $schoolId, 'user_id' => $proof->accountId],
        ], $schoolId, $proof);
        if ($account['status'] !== 200) {
            return response()->json($account['body'], $account['status']);
        }

        $body = $entitlements['body'];
        if (array_diff(StudentWireRelay::CONTEXTS, array_keys($body['wallets'])) !== []) {
            return response()->json(['state' => 'unavailable'], 503);
        }
        $body['evaluated_attributes'] = array_map(static fn (array $feature): object => (object) $feature['evaluated_attributes'], $body['features']);
        foreach ($body['features'] as &$feature) {
            $feature['evaluated_attributes'] = (object) $feature['evaluated_attributes'];
        }

        return response()->json($body);
    }

    public function requestRun(Request $request): JsonResponse
    {
        $payload = $request->validate([
            'operation_id' => ['sometimes', 'uuid'],
            'agent_code' => ['required', 'string', 'max:120'],
            'school_id' => ['required', 'uuid'],
            'service_context' => ['required', 'in:school_lesson,home_homework,tutor_workspace'],
            'input' => ['present', 'array'],
            'external_session_id' => ['sometimes', 'uuid'],
            'student_id' => ['sometimes', 'uuid'],
            'subject_type' => ['sometimes', 'string', 'max:120'],
            'subject_id' => ['sometimes', 'uuid'],
        ]);
        $operationId = $payload['operation_id'] ?? null;
        unset($payload['operation_id']);
        try {
            $proof = $this->identity->principal($request, 'ai');
        } catch (HttpExceptionInterface $error) {
            return response()->json(['state' => 'denied'], $error->getStatusCode());
        }

        $reply = $this->wire->call('ai.runs.request', ['request' => [
            ...$payload, 'initiated_by' => $proof->accountId,
        ]], $payload['school_id'], $proof, $operationId);

        return response()->json($reply['body'], $reply['status']);
    }
}
