<?php

declare(strict_types=1);

namespace App\Workspace\Live;

use App\Workspace\StudentActorProof;
use App\Workspace\StudentVoiceContinuityRelayPort;
use Ramsey\Uuid\Uuid;

final readonly class HttpStudentVoiceContinuityRelay implements StudentVoiceContinuityRelayPort
{
    public function __construct(private StudentWireRelay $wire) {}

    public function submitVoiceUtterance(StudentActorProof $proof, string $sessionId, string $operationId, array $payload, string $bodyDigest): array
    {
        $schoolId = $payload['school_id'];
        unset($payload['school_id']);
        $serviceContext = $payload['service_context'] ?? 'school_lesson';
        unset($payload['service_context']);

        $segments = [];
        foreach (array_values($payload['final_segments'] ?? []) as $position => $segment) {
            $segment = (array) $segment;
            $segments[] = [
                'event_id' => $segment['event_id'] ?? $segment['segment_id'] ?? null,
                'position' => $segment['position'] ?? $position,
                'text' => $segment['text'] ?? null,
            ];
        }
        $payload['final_segments'] = $segments;

        return $this->workspace('ai.voice.utterance', [
            'session_id' => $sessionId, 'service_context' => $serviceContext, 'utterance_payload' => $payload, 'body_digest' => $bodyDigest,
        ], $proof, $schoolId, $operationId);
    }

    public function reportPlayoutOrInterrupt(StudentActorProof $proof, string $sessionId, string $operationId, array $payload, string $bodyDigest): array
    {
        $schoolId = $payload['school_id'];
        unset($payload['school_id']);

        return $this->workspace('ai.voice.playout', [
            'session_id' => $sessionId, 'playout_event' => $payload, 'offset_ms' => $payload['interrupted_at_ms'] ?? null,
            'body_digest' => $bodyDigest,
        ], $proof, $schoolId, $operationId);
    }

    public function revokeVoiceContinuity(StudentActorProof $proof, string $sessionId, string $operationId, array $payload, string $bodyDigest): array
    {
        if ($proof->accountId === null) {
            return ['status' => 401, 'body' => ['state' => 'expired']];
        }
        if ($payload['reason'] === 'consent_withdrawn') {
            $withdrawal = $this->wire->call('identity.consent.revoke', ['request' => [
                'actor_id' => $proof->accountId, 'student_id' => $proof->accountId, 'type' => 'voice_processing',
                'scope' => 'platform', 'school_id' => null, 'policy_version' => 'voice_processing',
            ]], null, operationId: Uuid::uuid5(Uuid::NAMESPACE_URL, 'student/voice-consent/'.$operationId)->toString());
            if ($withdrawal['status'] !== 200) {
                return $withdrawal;
            }
        }

        return $this->workspace('ai.voice.revoke', [
            'session_id' => $sessionId, 'reason' => $payload['reason'], 'body_digest' => $bodyDigest,
            'target_key' => $payload['target_key'], 'expected_revision' => $payload['expected_revision'],
        ], $proof, $payload['school_id'], $operationId);
    }

    public function readVoiceTranscriptProjection(StudentActorProof $proof, string $sessionId): array
    {
        return $this->workspace('ai.voice.transcript', ['session_id' => $sessionId], $proof);
    }

    private function workspace(string $operation, array $payload, StudentActorProof $proof, ?string $schoolId = null, ?string $operationId = null): array
    {
        $reply = $this->wire->workspace($operation, $payload, $proof, $schoolId, $operationId);
        if ($reply['status'] === 503) {
            $reply['body']['reason'] = 'admitted_voice_continuity_deployment_unavailable';
        }

        return $reply;
    }
}
