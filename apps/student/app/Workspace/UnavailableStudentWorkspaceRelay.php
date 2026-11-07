<?php

declare(strict_types=1);

namespace App\Workspace;

/**
 * Fail-closed default production binding for StudentWorkspaceRelayPort (Variant A / I26 SC1-SC8).
 * When an upstream AI owner URL and service credential are configured, delegates to HttpStudentWorkspaceRelay;
 * otherwise returns truthful 503 unavailable without fabricating sessions, context, materials, or AI output.
 */
final class UnavailableStudentWorkspaceRelay implements StudentWorkspaceRelayPort
{
    public function __construct(
        private readonly HttpStudentWorkspaceRelay $http = new HttpStudentWorkspaceRelay,
    ) {}

    public function readContext(StudentActorProof $proof, array $selectors): array
    {
        return $this->configured()
            ? $this->http->readContext($proof, $selectors)
            : $this->unavailable('student_session_start_continuation_contract_unavailable');
    }

    public function discoverSessions(StudentActorProof $proof, array $query): array
    {
        return $this->configured()
            ? $this->http->discoverSessions($proof, $query)
            : $this->unavailable('student_session_start_continuation_contract_unavailable');
    }

    public function startSession(StudentActorProof $proof, string $operationId, array $payload, string $bodyDigest): array
    {
        return $this->configured()
            ? $this->http->startSession($proof, $operationId, $payload, $bodyDigest)
            : $this->unavailable('student_session_start_continuation_contract_unavailable');
    }

    public function readSession(StudentActorProof $proof, string $sessionId, ?string $selectionRevision): array
    {
        return $this->configured()
            ? $this->http->readSession($proof, $sessionId, $selectionRevision)
            : $this->unavailable('student_session_start_continuation_contract_unavailable');
    }

    public function updateContext(
        StudentActorProof $proof,
        string $sessionId,
        string $operationId,
        int $expectedRevision,
        string $selectionRevision,
        LearningContextPayload $context,
        string $bodyDigest,
    ): array {
        return $this->configured()
            ? $this->http->updateContext($proof, $sessionId, $operationId, $expectedRevision, $selectionRevision, $context, $bodyDigest)
            : $this->unavailable('student_session_start_continuation_contract_unavailable');
    }

    public function reconcile(StudentActorProof $proof, ?string $sessionId, ?string $operationId): array
    {
        return $this->configured()
            ? $this->http->reconcile($proof, $sessionId, $operationId)
            : [
                'status' => 503,
                'body' => [
                    'state' => 'unavailable',
                    'reconcile_status' => 'unknown',
                    'reason' => 'student_session_start_continuation_contract_unavailable',
                ],
            ];
    }

    public function continueTerminalSession(
        StudentActorProof $proof,
        string $sessionId,
        string $operationId,
        string $selectionRevision,
    ): array {
        return $this->configured()
            ? $this->http->continueTerminalSession($proof, $sessionId, $operationId, $selectionRevision)
            : $this->unavailable('terminal_continuation_policy_unavailable');
    }

    public function requestHandoff(
        StudentActorProof $proof,
        string $sessionId,
        string $operationId,
        string $selectionRevision,
        string $problemSummary,
        string $bodyDigest,
    ): array {
        return $this->configured()
            ? $this->http->requestHandoff($proof, $sessionId, $operationId, $selectionRevision, $problemSummary, $bodyDigest)
            : [
                'status' => 503,
                'body' => [
                    'state' => 'unavailable',
                    'handoff_status' => 'unavailable',
                    'reason' => 'handoff_receiver_unavailable',
                ],
            ];
    }

    public function readHandoffStatus(StudentActorProof $proof, string $sessionId, string $operationId): array
    {
        return $this->configured()
            ? $this->http->readHandoffStatus($proof, $sessionId, $operationId)
            : [
                'status' => 503,
                'body' => [
                    'state' => 'unavailable',
                    'handoff_status' => 'unavailable',
                    'reason' => 'handoff_receiver_unavailable',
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
