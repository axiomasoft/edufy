<?php

declare(strict_types=1);

namespace AiCore\Application\Observations;

use AiCore\Contracts\Observations\HumanHandoffReceiverPort;
use AiCore\Contracts\Observations\HumanHandoffRepositoryPort;
use AiCore\Contracts\Observations\ObservationDecisionAuthorityPort;
use AiCore\Contracts\Observations\ObservationSourceCustodyPort;
use AiCore\Domain\Sessions\Enums\AiSessionStatus;
use AiCore\Domain\Sessions\Models\AiSession;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Throwable;

/**
 * Minimal authorized ordinary educational human handoff (I12 OH6, OH7; H1–H5, L2).
 *
 * Works deterministically without LLM generation or billing capture, never leaks full transcripts
 * or foreign context, binds exact confirmation digest, keeps EducationSession open, and preserves CrisisFork.
 */
final class LearningHumanHandoff
{
    public function __construct(
        private readonly ObservationDecisionAuthorityPort $authority,
        private readonly ObservationSourceCustodyPort $sourceCustody,
        private readonly HumanHandoffReceiverPort $receiver,
        private readonly HumanHandoffRepositoryPort $repository,
    ) {}

    /**
     * Deterministically prepare a minimal 5-field educational handoff preview without LLM or billing capture (H1, H2).
     *
     * @param  array<string, mixed>  $request
     * @return array<string, mixed>
     */
    public function prepareHandoff(array $request): array
    {
        if (DB::transactionLevel() !== 0) {
            throw new LogicException('Human handoff preparation must run outside an open SQL transaction.');
        }

        $actorId = (string) ($request['actor_id'] ?? '');
        $studentId = (string) ($request['student_id'] ?? '');
        $sessionId = (string) ($request['session_id'] ?? '');
        $contextKind = (string) ($request['context_kind'] ?? 'school');
        $schoolId = isset($request['school_id']) ? (string) $request['school_id'] : null;
        $recipientId = (string) ($request['recipient_id'] ?? '');
        $purpose = (string) ($request['purpose'] ?? 'educational.teacher_assistance');
        $handoffKey = (string) ($request['handoff_key'] ?? '');

        if ($handoffKey === '' || $sessionId === '' || $recipientId === '') {
            throw new InvalidArgumentException('Human handoff requires handoff_key, session_id, and recipient_id.');
        }
        if ($contextKind === 'school' && ($schoolId === null || $schoolId === '')) {
            throw new AuthorizationException('SCHOOL_HANDOFF_REQUIRES_SCHOOL_ID');
        }
        if ($contextKind === 'private' && $schoolId !== null) {
            throw new AuthorizationException('PRIVATE_HANDOFF_FORBIDS_SCHOOL_ID');
        }

        $owner = $schoolId ?? $studentId;
        if (! in_array($contextKind, ['private', 'school'], true) || ! Str::isUuid($owner)) {
            throw new InvalidArgumentException('Invalid handoff scope.');
        }
        $tenantScope = $contextKind.':'.strtolower($owner);

        // Reject any attempt to include raw transcript or sensitive fields in handoff request.
        if (isset($request['raw_transcript']) || isset($request['full_messages']) || isset($request['credentials'])) {
            throw new DomainException('HANDOFF_FORBIDS_FULL_TRANSCRIPT_OR_CREDENTIALS');
        }

        $auth = $this->authority->authorizeObservationDecision(
            actorId: $actorId,
            learnerId: $studentId,
            contextKind: $contextKind,
            schoolId: $schoolId,
            action: 'prepare_handoff:'.$recipientId.':'.$purpose,
        );
        if (! $auth['allowed'] || $auth['context_kind'] !== $contextKind || $auth['school_id'] !== $schoolId) {
            throw new AuthorizationException('HANDOFF_PREPARE_DENIED:'.($auth['reason'] ?? 'denied'));
        }

        /** @var array<string, string> $sourceRevisions */
        $sourceRevisions = [];
        foreach ($request['sources'] ?? [] as $src) {
            $kind = (string) ($src['source_kind'] ?? 'material');
            $id = (string) ($src['source_id'] ?? '');
            $state = $this->sourceCustody->inspectSourceState($kind, $id, $studentId);
            if ($state['status'] !== 'available') {
                throw new DomainException('HANDOFF_SOURCE_UNAVAILABLE:'.$id);
            }
            $sourceRevisions[$kind.':'.$id] = (string) $state['source_content_revision'];
        }
        ksort($sourceRevisions, SORT_STRING);

        $materials = array_values(array_map($this->sanitizeField(...), $request['materials'] ?? []));
        $summary = [
            'goal' => $this->sanitizeField((string) ($request['goal'] ?? '')),
            'progress' => $this->sanitizeField((string) ($request['progress'] ?? '')),
            'problem' => $this->sanitizeField((string) ($request['problem'] ?? '')),
            'materials' => $materials,
            'next_step' => $this->sanitizeField((string) ($request['next_step'] ?? '')),
        ];

        $confirmationDigest = $this->computeConfirmationDigest(
            sessionId: $sessionId,
            contextKind: $contextKind,
            schoolId: $schoolId,
            recipientId: $recipientId,
            purpose: $purpose,
            summary: $summary,
            sourceRevisions: $sourceRevisions,
        );

        $record = [
            'tenant_scope' => $tenantScope,
            'source_conversation_ref' => $request['source_conversation_ref'] ?? $sessionId,
            'assignment_version' => 1,
            'handoff_key' => $handoffKey,
            'session_id' => $sessionId,
            'student_id' => $studentId,
            'context_kind' => $contextKind,
            'school_id' => $schoolId,
            'recipient_id' => $recipientId,
            'purpose' => $purpose,
            'summary' => $summary,
            'source_revisions' => $sourceRevisions,
            'confirmation_digest' => $confirmationDigest,
            'state' => 'prepared',
            'receipt_id' => null,
            'llm_invoked' => false,
            'billing_captured' => false,
        ];

        $this->repository->prepare($record, $actorId);

        return $record;
    }

    /**
     * Cancel a prepared handoff before dispatch; guarantees zero receiver delivery (H2).
     *
     * @return array<string, mixed>
     */
    public function cancelPreparedHandoff(string $actorId, string $handoffKey, string $tenantScope): array
    {
        $record = $this->repository->find($tenantScope, $handoffKey);
        if ($record['state'] !== 'prepared') {
            throw new DomainException('ONLY_PREPARED_HANDOFF_CAN_BE_CANCELLED:'.$record['state']);
        }

        return $this->repository->transition($tenantScope, $handoffKey, 'prepared', 'cancelled', $actorId);
    }

    /**
     * Confirm and dispatch a prepared handoff outside SQL locks, keeping the EducationSession active (H2, H3, H4, H5).
     *
     * @param  array<string, mixed>  $confirmation
     * @return array<string, mixed>
     */
    public function confirmAndDispatchHandoff(
        string $actorId,
        string $handoffKey,
        string $expectedConfirmationDigest,
        string $tenantScope,
        array $confirmation = [],
    ): array {
        if (DB::transactionLevel() !== 0) {
            throw new LogicException('Human handoff dispatch must run outside an open SQL transaction.');
        }

        $record = $this->repository->find($tenantScope, $handoffKey);
        if (in_array($record['state'], ['cancelled', 'withdrawn', 'withdrawn_after_disclosure'], true)) {
            throw new DomainException('HANDOFF_ALREADY_TERMINATED:'.$record['state']);
        }
        // Reconcile uncertain delivery before any resend.
        if ($record['state'] !== 'prepared') {
            if (! hash_equals($record['confirmation_digest'], $expectedConfirmationDigest)) {
                throw new DomainException('HANDOFF_CONFIRMATION_MISMATCH_CONFLICT');
            }

            return array_merge($record, ['replayed' => true]);
        }

        // Verify confirmation parameters match the prepared record exactly.
        if (isset($confirmation['recipient_id']) && $confirmation['recipient_id'] !== $record['recipient_id']) {
            throw new DomainException('HANDOFF_RECIPIENT_CHANGED_AFTER_PREPARE');
        }
        if (isset($confirmation['purpose']) && $confirmation['purpose'] !== $record['purpose']) {
            throw new DomainException('HANDOFF_PURPOSE_CHANGED_AFTER_PREPARE');
        }
        if (isset($confirmation['summary']) && $confirmation['summary'] !== $record['summary']) {
            throw new DomainException('HANDOFF_SUMMARY_CHANGED_AFTER_PREPARE');
        }
        if (! hash_equals($record['confirmation_digest'], $expectedConfirmationDigest)) {
            throw new DomainException('HANDOFF_CONFIRMATION_MISMATCH_CONFLICT');
        }

        // Re-verify live authority before dispatch.
        $auth = $this->authority->authorizeObservationDecision(
            actorId: $actorId,
            learnerId: $record['student_id'],
            contextKind: $record['context_kind'],
            schoolId: $record['school_id'],
            action: 'dispatch_handoff:'.$record['recipient_id'].':'.$record['purpose'],
        );
        if (! $auth['allowed'] || $auth['context_kind'] !== $record['context_kind'] || $auth['school_id'] !== $record['school_id']) {
            throw new AuthorizationException('HANDOFF_DISPATCH_DENIED:'.($auth['reason'] ?? 'denied'));
        }

        // Re-verify live source revisions so a withdrawn/corrected source cannot be dispatched under a stale confirmation!
        foreach ($record['source_revisions'] as $key => $expectedRev) {
            [$kind, $id] = explode(':', $key, 2);
            $state = $this->sourceCustody->inspectSourceState($kind, $id, $record['student_id']);
            if ($state['status'] !== 'available' || $state['source_content_revision'] !== $expectedRev) {
                throw new DomainException('HANDOFF_SOURCE_DRIFT_BEFORE_DISPATCH:'.$key);
            }
        }

        // If the session exists, verify it remains active and open (ordinary handoff never closes EducationSession!).
        $session = AiSession::query()->find($record['session_id']);
        if ($session instanceof AiSession && $session->status !== AiSessionStatus::Active) {
            throw new LogicException('Ordinary human handoff requires an active EducationSession and keeps it open.');
        }

        $this->repository->transition($tenantScope, $handoffKey, 'prepared', 'pending_dispatch', $actorId);

        try {
            $delivery = $this->receiver->submitHandoff(
                handoffKey: $handoffKey,
                sessionId: $record['session_id'],
                contextKind: $record['context_kind'],
                schoolId: $record['school_id'],
                recipientId: $record['recipient_id'],
                purpose: $record['purpose'],
                summary: $record['summary'],
                confirmationDigest: $record['confirmation_digest'],
            );
        } catch (Throwable $error) {
            $this->repository->transition($tenantScope, $handoffKey, 'pending_dispatch', 'delivery_unknown', $actorId);
            throw $error;
        }

        $outcome = $delivery['outcome'];
        if ($outcome === 'rejected') {
            $this->repository->transition($tenantScope, $handoffKey, 'pending_dispatch', 'prepared', $actorId);
            throw new DomainException('HANDOFF_RECEIVER_REJECTED:'.($delivery['reason'] ?? 'rejected'));
        }

        $to = match ($outcome) {
            'receiver_persisted' => 'receiver_persisted',
            'human_acknowledged' => 'human_acknowledged',
            default => 'delivery_unknown',
        };
        $record = $this->repository->transition(
            $tenantScope, $handoffKey, 'pending_dispatch', $to, $actorId, $delivery['receipt_id'] ?? null,
        );

        // Verify session is still open after handoff.
        if ($session instanceof AiSession) {
            $session->refresh();
            if ($session->status !== AiSessionStatus::Active) {
                throw new LogicException('EducationSession must remain active after ordinary human handoff.');
            }
        }

        return array_merge($record, ['replayed' => false]);
    }

    /**
     * Reconcile an unknown delivery via receiver status query before any retry (never blind-resending!) (H4).
     *
     * @return array<string, mixed>
     */
    public function reconcileHandoffStatus(string $handoffKey, string $tenantScope): array
    {
        if (DB::transactionLevel() !== 0) {
            throw new LogicException('Handoff reconciliation must run outside an open SQL transaction.');
        }

        $record = $this->repository->find($tenantScope, $handoffKey);
        $from = $record['state'];
        if (! in_array($from, ['pending_dispatch', 'delivery_unknown', 'receiver_persisted', 'claimed', 'human_acknowledged', 'response_submitted'], true)) {
            return $record;
        }
        $status = $this->receiver->queryHandoffStatus($handoffKey);
        $remote = $status['state'];
        if ($remote === 'withdrawn') {
            return $this->repository->withdraw($tenantScope, $handoffKey, 'receiver');
        }

        $to = match ($remote) {
            'human_acknowledged' => in_array($from, ['human_acknowledged', 'response_submitted'], true) ? null : $remote,
            'receiver_persisted' => in_array($from, ['pending_dispatch', 'delivery_unknown'], true) ? $remote : null,
            'absent' => $from === 'delivery_unknown' ? 'prepared' : null,
            default => null,
        };

        return $to === null ? $record : $this->repository->transition(
            $tenantScope, $handoffKey, $from, $to, 'receiver', $status['receipt_id'] ?? null,
        );
    }

    /** @return array{assignment_version: int, claim_token: string} */
    public function claimHandoff(string $tenantScope, string $handoffKey, string $teacherId, int $expectedVersion, int $leaseSeconds): array
    {
        $record = $this->repository->find($tenantScope, $handoffKey);
        if (! in_array($record['state'], ['receiver_persisted', 'claimed'], true)) {
            throw new ConflictHttpException('claim_lost');
        }
        $auth = $this->authority->authorizeObservationDecision(
            actorId: $teacherId, learnerId: $record['student_id'], contextKind: $record['context_kind'],
            schoolId: $record['school_id'], action: 'claim_handoff:'.$record['recipient_id'].':'.$record['purpose'],
        );
        if (! $auth['allowed'] || $auth['context_kind'] !== $record['context_kind'] || $auth['school_id'] !== $record['school_id']) {
            throw new AuthorizationException('HANDOFF_CLAIM_DENIED');
        }

        return $this->repository->claim($tenantScope, $handoffKey, $teacherId, $expectedVersion, $leaseSeconds);
    }

    public function submitTeacherResponse(string $tenantScope, string $handoffKey, string $teacherId, string $claimToken, int $version, string $response): string
    {
        return $this->repository->submitResponse($tenantScope, $handoffKey, $teacherId, $claimToken, $version, $response);
    }

    /** @return array<string, mixed> */
    public function withdrawDispatchedHandoff(string $handoffKey, string $reason, string $tenantScope, string $actorId): array
    {
        if (DB::transactionLevel() !== 0) {
            throw new LogicException('Handoff withdrawal must run outside an open SQL transaction.');
        }

        // Fence the outbox first. Receiver withdrawal is idempotent and can be retried after a lost ACK.
        $record = $this->repository->withdraw($tenantScope, $handoffKey, $actorId);
        if (! in_array($record['previous_state'], ['prepared', 'cancelled'], true)) {
            $notice = $record['state'] === 'withdrawn_after_disclosure'
                ? 'withdrawn_after_disclosure:'.$record['claimed_by_teacher_id']
                : $reason;
            $this->receiver->withdrawHandoff($handoffKey, $notice);
        }

        return $record;
    }

    /**
     * @param  array{goal: string, progress: string, problem: string, materials: list<string>, next_step: string}  $summary
     * @param  array<string, string>  $sourceRevisions
     */
    private function computeConfirmationDigest(
        string $sessionId,
        string $contextKind,
        ?string $schoolId,
        string $recipientId,
        string $purpose,
        array $summary,
        array $sourceRevisions,
    ): string {
        return hash('sha256', (string) json_encode([
            'session_id' => $sessionId,
            'context_kind' => $contextKind,
            'school_id' => $schoolId,
            'recipient_id' => $recipientId,
            'purpose' => $purpose,
            'summary' => $summary,
            'source_revisions' => $sourceRevisions,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    private function sanitizeField(string $value): string
    {
        $trimmed = trim($value);
        if ($trimmed === '' || mb_strlen($trimmed, 'UTF-8') > 1000) {
            throw new InvalidArgumentException('Handoff summary fields must be non-empty and at most 1000 Unicode characters.');
        }
        $lower = mb_strtolower($trimmed, 'UTF-8');
        foreach (['bearer ', 'password:', 'secret_token', 'raw_transcript'] as $forbidden) {
            if (str_contains($lower, $forbidden)) {
                throw new DomainException('HANDOFF_SUMMARY_CONTAINS_PROHIBITED_SECRET_OR_TRANSCRIPT');
            }
        }

        return $trimmed;
    }
}
