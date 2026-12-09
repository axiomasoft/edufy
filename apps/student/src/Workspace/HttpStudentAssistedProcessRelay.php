<?php

declare(strict_types=1);

namespace App\Workspace\Live;

use App\Workspace\StudentActorProof;
use App\Workspace\StudentAssistedProcessRelayPort;

final readonly class HttpStudentAssistedProcessRelay implements StudentAssistedProcessRelayPort
{
    public function __construct(private StudentWireRelay $wire) {}

    public function readAssistedProcessView(StudentActorProof $proof, string $processId, string $schoolId, string $processKind,
        string $audience, ?string $studentId = null, ?string $factRevision = null): array
    {
        $reply = $this->wire->call('school.assisted_processes.read', array_filter([
            'process_id' => $processId, 'school_id' => $schoolId, 'process_kind' => $processKind, 'audience' => $audience,
            'student_id' => $studentId, 'fact_revision' => $factRevision,
        ], static fn ($value) => $value !== null), $schoolId);
        if ($reply['status'] === 200) {
            $this->wire->remember('processes', $processId, $schoolId);
        }

        return $reply;
    }

    public function confirmAssistedProcessAction(StudentActorProof $proof, string $processId, string $operationId, array $payload, string $bodyDigest): array
    {
        $this->wire->remember('processes', $processId, $payload['school_id']);

        return $this->wire->call('school.assisted_processes.act', [
            ...$payload, 'process_id' => $processId, 'body_digest' => $bodyDigest,
            'action_payload' => (object) ($payload['action_payload'] ?? []),
        ], $payload['school_id'], operationId: $operationId);
    }

    public function reconcileAssistedProcessAction(StudentActorProof $proof, string $processId, string $operationId): array
    {
        $schoolId = $this->wire->selector('processes', $processId);
        if ($schoolId === null) {
            return ['status' => 404, 'body' => ['state' => 'not_found']];
        }

        return $this->wire->call('school.assisted_processes.action_status', [
            'process_id' => $processId, 'target_operation_id' => $operationId,
        ], $schoolId);
    }
}
