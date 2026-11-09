<?php

declare(strict_types=1);

namespace AiCore\Application\Observations;

use AiCore\Contracts\Observations\HumanHandoffReceiverPort;
use AiCore\Contracts\Observations\ObservationDecisionAuthorityPort;
use AiCore\Contracts\Observations\ObservationSourceCustodyPort;
use AiCore\Domain\Sessions\Enums\AiSessionStatus;
use AiCore\Domain\Sessions\Models\AiSession;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use LogicException;

/**
 * Minimal authorized ordinary educational human handoff (I12 OH6, OH7; H1–H5, L2).
 *
 * Works deterministically without LLM generation or billing capture, never leaks full transcripts
 * or foreign context, binds exact confirmation digest, keeps EducationSession open, and preserves CrisisFork.
 */
final class LearningHumanHandoff
{
    /**
     * @var array<string, array{
     *     handoff_key: string,
     *     session_id: string,
     *     student_id: string,
     *     context_kind: 'school'|'private',
     *     school_id: ?string,
     *     recipient_id: string,
     *     purpose: string,
     *     summary: array{goal: string, progress: string, problem: string, materials: list<string>, next_step: string},
     *     source_revisions: array<string, string>,
     *     confirmation_digest: string,
     *     state: 'prepared'|'pending_dispatch'|'delivery_unknown'|'receiver_persisted'|'human_acknowledged'|'cancelled'|'withdrawn',
     *     receipt_id: ?string
     * }>
     */
    private array $handoffs = [];

    public function __construct(
        private readonly ObservationDecisionAuthorityPort $authority,
        private readonly ObservationSourceCustodyPort $sourceCustody,
        private readonly HumanHandoffReceiverPort $receiver,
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
        if (! ($auth['allowed'] ?? false) || $auth['context_kind'] !== $contextKind || $auth['school_id'] !== $schoolId) {
            throw new AuthorizationException('HANDOFF_PREPARE_DENIED:'.($auth['reason'] ?? 'denied'));
        }

        /** @var array<string, string> $sourceRevisions */
        $sourceRevisions = [];
        foreach ($request['sources'] ?? [] as $src) {
            $kind = (string) ($src['source_kind'] ?? 'material');
            $id = (string) ($src['source_id'] ?? '');
            $state = $this->sourceCustody->inspectSourceState($kind, $id, $studentId);
            if (($state['status'] ?? '') !== 'available') {
                throw new DomainException('HANDOFF_SOURCE_UNAVAILABLE:'.$id);
            }
            $sourceRevisions[$kind.':'.$id] = (string) $state['source_content_revision'];
        }
        ksort($sourceRevisions, SORT_STRING);

        $materials = array_values(array_map('strval', $request['materials'] ?? []));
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

        $this->handoffs[$handoffKey] = $record;

        return $record;
    }

    /**
     * Cancel a prepared handoff before dispatch; guarantees zero receiver delivery (H2).
     *
     * @return array<string, mixed>
     */
    public function cancelPreparedHandoff(string $actorId, string $handoffKey): array
    {
        $record = $this->handoffs[$handoffKey] ?? null;
        if ($record === null) {
            throw new DomainException('HANDOFF_NOT_FOUND');
        }
        if ($record['state'] !== 'prepared') {
            throw new DomainException('ONLY_PREPARED_HANDOFF_CAN_BE_CANCELLED:'.$record['state']);
        }

        $record['state'] = 'cancelled';
        $this->handoffs[$handoffKey] = $record;

        return $record;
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
        array $confirmation = [],
    ): array {
        if (DB::transactionLevel() !== 0) {
            throw new LogicException('Human handoff dispatch must run outside an open SQL transaction.');
        }

        $record = $this->handoffs[$handoffKey] ?? null;
        if ($record === null) {
            throw new DomainException('HANDOFF_NOT_FOUND');
        }
        if ($record['state'] === 'cancelled' || $record['state'] === 'withdrawn') {
            throw new DomainException('HANDOFF_ALREADY_TERMINATED:'.$record['state']);
        }
        // Idempotent replay if already persisted or acknowledged with matching digest.
        if (in_array($record['state'], ['receiver_persisted', 'human_acknowledged'], true)) {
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
        if (! ($auth['allowed'] ?? false)) {
            throw new AuthorizationException('HANDOFF_DISPATCH_DENIED:'.($auth['reason'] ?? 'denied'));
        }

        // Re-verify live source revisions so a withdrawn/corrected source cannot be dispatched under a stale confirmation!
        foreach ($record['source_revisions'] as $key => $expectedRev) {
            [$kind, $id] = explode(':', $key, 2);
            $state = $this->sourceCustody->inspectSourceState($kind, $id, $record['student_id']);
            if (($state['status'] ?? '') !== 'available' || ($state['source_content_revision'] ?? '') !== $expectedRev) {
                throw new DomainException('HANDOFF_SOURCE_DRIFT_BEFORE_DISPATCH:'.$key);
            }
        }

        // If the session exists in PG16, verify it remains active and open (ordinary handoff never closes EducationSession!).
        $session = AiSession::query()->find($record['session_id']);
        if ($session instanceof AiSession && $session->status !== AiSessionStatus::Active) {
            throw new LogicException('Ordinary human handoff requires an active EducationSession and keeps it open.');
        }

        $record['state'] = 'pending_dispatch';
        $this->handoffs[$handoffKey] = $record;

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

        $outcome = (string) ($delivery['outcome'] ?? 'delivery_unknown');
        if ($outcome === 'rejected') {
            throw new DomainException('HANDOFF_RECEIVER_REJECTED:'.($delivery['reason'] ?? 'rejected'));
        }

        $record['state'] = match ($outcome) {
            'receiver_persisted' => 'receiver_persisted',
            'human_acknowledged' => 'human_acknowledged',
            default => 'delivery_unknown',
        };
        $record['receipt_id'] = $delivery['receipt_id'] ?? null;
        $this->handoffs[$handoffKey] = $record;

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
    public function reconcileHandoffStatus(string $handoffKey): array
    {
        if (DB::transactionLevel() !== 0) {
            throw new LogicException('Handoff reconciliation must run outside an open SQL transaction.');
        }

        $record = $this->handoffs[$handoffKey] ?? null;
        if ($record === null) {
            throw new DomainException('HANDOFF_NOT_FOUND');
        }

        $status = $this->receiver->queryHandoffStatus($handoffKey);
        $remoteState = (string) ($status['state'] ?? 'absent');

        if (in_array($remoteState, ['receiver_persisted', 'human_acknowledged', 'withdrawn'], true)) {
            $record['state'] = $remoteState;
            $record['receipt_id'] = $status['receipt_id'] ?? $record['receipt_id'];
            $this->handoffs[$handoffKey] = $record;

            return $record;
        }

        if ($remoteState === 'absent' && $record['state'] === 'delivery_unknown') {
            $record['state'] = 'prepared';
            $this->handoffs[$handoffKey] = $record;
        }

        return $record;
    }

    /**
     * Withdraw a previously dispatched handoff when its underlying source is deleted/corrected or consent is revoked (H4).
     *
     * @return array<string, mixed>
     */
    public function withdrawDispatchedHandoff(string $handoffKey, string $reason): array
    {
        if (DB::transactionLevel() !== 0) {
            throw new LogicException('Handoff withdrawal must run outside an open SQL transaction.');
        }

        $record = $this->handoffs[$handoffKey] ?? null;
        if ($record === null) {
            throw new DomainException('HANDOFF_NOT_FOUND');
        }

        $res = $this->receiver->withdrawHandoff($handoffKey, $reason);
        $record['state'] = 'withdrawn';
        $record['receipt_id'] = $res['receipt_id'] ?? $record['receipt_id'];
        $this->handoffs[$handoffKey] = $record;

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
