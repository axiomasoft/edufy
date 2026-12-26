<?php

declare(strict_types=1);

namespace App\Workspace;

/**
 * Fail-closed default production binding for StudentTextJourneyRelayPort (P09 / I32, I33).
 */
final class UnavailableStudentTextJourneyRelay implements StudentTextJourneyRelayPort
{
    public function __construct(
        private readonly HttpStudentTextJourneyRelay $http = new HttpStudentTextJourneyRelay,
    ) {}

    public function submitTurn(
        StudentActorProof $proof,
        string $sessionId,
        string $operationId,
        array $payload,
        string $bodyDigest,
    ): array {
        return $this->configured()
            ? $this->http->submitTurn($proof, $sessionId, $operationId, $payload, $bodyDigest)
            : $this->unavailable('admitted_text_journey_deployment_unavailable');
    }

    public function readTurnHistory(
        StudentActorProof $proof,
        string $sessionId,
        ?int $afterTurn = null,
        ?string $selectionRevision = null,
    ): array {
        return $this->configured()
            ? $this->http->readTurnHistory($proof, $sessionId, $afterTurn, $selectionRevision)
            : $this->unavailable('admitted_text_journey_deployment_unavailable');
    }

    public function readTurnStatus(
        StudentActorProof $proof,
        string $sessionId,
        string $operationId,
    ): array {
        return $this->configured()
            ? $this->http->readTurnStatus($proof, $sessionId, $operationId)
            : [
                'status' => 503,
                'body' => [
                    'state' => 'unavailable',
                    'reconcile_status' => 'unknown',
                    'reason' => 'admitted_text_journey_deployment_unavailable',
                ],
            ];
    }

    public function continueRuntimeSession(
        StudentActorProof $proof,
        string $sessionId,
        string $operationId,
        string $selectionRevision,
        int $expectedTurnSequence,
    ): array {
        return $this->configured()
            ? $this->http->continueRuntimeSession($proof, $sessionId, $operationId, $selectionRevision, $expectedTurnSequence)
            : $this->unavailable('student_runtime_continuation_unavailable');
    }

    private function configured(): bool
    {
        $url = config('student.ai_url');
        $secret = config('student.ai_service_credential');

        return is_string($url) && $url !== '' && is_string($secret) && $secret !== '';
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
