<?php

declare(strict_types=1);

namespace App\Workspace;

/**
 * Fail-closed default production binding for StudentVoiceContinuityRelayPort (P12 / I42).
 */
final class UnavailableStudentVoiceContinuityRelay implements StudentVoiceContinuityRelayPort
{
    public function __construct(
        private readonly HttpStudentVoiceContinuityRelay $http = new HttpStudentVoiceContinuityRelay,
    ) {}

    public function submitVoiceUtterance(
        StudentActorProof $proof,
        string $sessionId,
        string $operationId,
        array $payload,
        string $bodyDigest,
    ): array {
        return $this->configured()
            ? $this->http->submitVoiceUtterance($proof, $sessionId, $operationId, $payload, $bodyDigest)
            : $this->unavailable('admitted_voice_continuity_deployment_unavailable');
    }

    public function reportPlayoutOrInterrupt(
        StudentActorProof $proof,
        string $sessionId,
        string $operationId,
        array $payload,
        string $bodyDigest,
    ): array {
        return $this->configured()
            ? $this->http->reportPlayoutOrInterrupt($proof, $sessionId, $operationId, $payload, $bodyDigest)
            : $this->unavailable('admitted_voice_continuity_deployment_unavailable');
    }

    public function revokeVoiceContinuity(
        StudentActorProof $proof,
        string $sessionId,
        string $operationId,
        array $payload,
        string $bodyDigest,
    ): array {
        return $this->configured()
            ? $this->http->revokeVoiceContinuity($proof, $sessionId, $operationId, $payload, $bodyDigest)
            : $this->unavailable('admitted_voice_continuity_deployment_unavailable');
    }

    public function readVoiceTranscriptProjection(
        StudentActorProof $proof,
        string $sessionId,
    ): array {
        return $this->configured()
            ? $this->http->readVoiceTranscriptProjection($proof, $sessionId)
            : $this->unavailable('admitted_voice_continuity_deployment_unavailable');
    }

    private function configured(): bool
    {
        $url = config('student.ai_url');
        $secret = config('student.ai_service_credential');
        $voiceEnabled = config('student.voice_continuity_enabled', false);

        return $voiceEnabled === true && is_string($url) && $url !== '' && is_string($secret) && $secret !== '';
    }

    private function unavailable(string $reason): array
    {
        return [
            'status' => 503,
            'body' => [
                'state' => 'unavailable',
                'reason' => $reason,
            ],
        ];
    }
}
