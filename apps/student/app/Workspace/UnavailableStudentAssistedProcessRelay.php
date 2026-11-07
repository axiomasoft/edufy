<?php

declare(strict_types=1);

namespace App\Workspace;

/**
 * Fail-closed default production binding for StudentAssistedProcessRelayPort (P10 / I34, I45).
 */
final class UnavailableStudentAssistedProcessRelay implements StudentAssistedProcessRelayPort
{
    public function __construct(
        private readonly HttpStudentAssistedProcessRelay $http = new HttpStudentAssistedProcessRelay,
    ) {}

    public function readAssistedProcessView(
        StudentActorProof $proof,
        string $processId,
        string $schoolId,
        string $processKind,
        string $audience,
        ?string $studentId = null,
        ?string $factRevision = null,
    ): array {
        return $this->configured()
            ? $this->http->readAssistedProcessView($proof, $processId, $schoolId, $processKind, $audience, $studentId, $factRevision)
            : $this->unavailable('assisted_process_protocol_unavailable');
    }

    public function confirmAssistedProcessAction(
        StudentActorProof $proof,
        string $processId,
        string $operationId,
        array $payload,
        string $bodyDigest,
    ): array {
        return $this->configured()
            ? $this->http->confirmAssistedProcessAction($proof, $processId, $operationId, $payload, $bodyDigest)
            : $this->unavailable('qualified_actions_protocol_unavailable');
    }

    public function reconcileAssistedProcessAction(
        StudentActorProof $proof,
        string $processId,
        string $operationId,
    ): array {
        return $this->configured()
            ? $this->http->reconcileAssistedProcessAction($proof, $processId, $operationId)
            : [
                'status' => 503,
                'body' => [
                    'state' => 'unavailable',
                    'reconcile_status' => 'unknown',
                    'reason' => 'qualified_actions_protocol_unavailable',
                ],
            ];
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
