<?php

declare(strict_types=1);

namespace App\Workspace\Live;

use App\Workspace\StudentActorProof;
use App\Workspace\StudentTextJourneyRelayPort;

final readonly class HttpStudentTextJourneyRelay implements StudentTextJourneyRelayPort
{
    public function __construct(private StudentWireRelay $wire) {}

    public function submitTurn(StudentActorProof $proof, string $sessionId, string $operationId, array $payload, string $bodyDigest): array
    {
        if ($proof->accountId === null) {
            return ['status' => 401, 'body' => ['state' => 'expired']];
        }

        $reply = $this->wire->call('ai.runs.request', ['request' => [
            'agent_code' => 'student_tutor_turn',
            'school_id' => $payload['school_id'],
            'service_context' => $payload['service_context'] ?? 'school_lesson',
            'external_session_id' => $sessionId,
            'initiated_by' => $proof->accountId,
            'input' => [
                'session_id' => $sessionId, 'message_text' => $payload['message_text'],
                'turn_sequence' => $payload['turn_sequence'], 'selection_revision' => $payload['selection_revision'],
                'body_digest' => $bodyDigest,
            ],
        ]], $payload['school_id'], $proof, $operationId);
        if ($reply['status'] === 202) {
            $this->wire->remember('sessions', $sessionId, $payload['school_id']);
            $this->wire->remember('operations', $operationId, $payload['school_id']);
            $reply['body'] += [
                'state' => 'turn_pending', 'session_id' => $sessionId, 'operation_id' => $operationId,
                'turn_sequence' => $payload['turn_sequence'],
            ];
        }

        return $reply;
    }

    public function readTurnHistory(StudentActorProof $proof, string $sessionId, ?int $afterTurn = null, ?string $selectionRevision = null): array
    {
        return $this->wire->workspace('ai.turns.list', [
            'session_id' => $sessionId, 'after_turn' => $afterTurn, 'selection_revision' => $selectionRevision,
        ], $proof);
    }

    public function readTurnStatus(StudentActorProof $proof, string $sessionId, string $operationId): array
    {
        return $this->wire->workspace('ai.turns.status', ['session_id' => $sessionId, 'target_operation_id' => $operationId], $proof);
    }

    public function continueRuntimeSession(StudentActorProof $proof, string $sessionId, string $operationId,
        string $selectionRevision, int $expectedTurnSequence): array
    {
        return $this->wire->workspace('ai.turns.continue', [
            'session_id' => $sessionId, 'selection_revision' => $selectionRevision, 'expected_turn_sequence' => $expectedTurnSequence,
        ], $proof, operationId: $operationId);
    }
}
