<?php

declare(strict_types=1);

namespace AiCore\Application\Observations;

use AiCore\Contracts\Observations\ObservationDecisionAuthorityPort;
use AiCore\Contracts\Observations\ObservationSourceCustodyPort;
use AiCore\Domain\Models\KnowledgeMapEntry;
use AiCore\Domain\Models\WireCommand;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;

/**
 * Manages source-bound EducationSession observations (I12 OH1–OH5, OH8, OH9; O1–O10, L1).
 *
 * Enforces strict separation between source_content_revision, learning_context_revision,
 * candidate_decision_revision, and observed_at timestamps, and coordinates with idt_knowledge_map.
 */
final class LearningObservationLifecycle
{
    private const array PROHIBITED_CATEGORIES = [
        'diagnosis',
        'medical_claim',
        'psychological_label',
        'secret',
        'credential',
        'incidental_emotion',
        'third_party_data',
        'prompt_injection',
    ];

    /**
     * @var array<string, array{
     *     observation_id: string,
     *     session_id: string,
     *     student_id: string,
     *     context_kind: 'school'|'private',
     *     school_id: ?string,
     *     discipline_id: string,
     *     topic: string,
     *     kb_topic_id: ?string,
     *     source_kind: 'message'|'material',
     *     source_id: string,
     *     source_content_revision: string,
     *     learning_context_revision: int,
     *     candidate_decision_revision: int,
     *     observed_at: string,
     *     category: string,
     *     claim_text: string,
     *     mastery: float,
     *     sessions_increment: int,
     *     errors_increment: int,
     *     state: 'candidate'|'accepted'|'rejected'|'suspended'|'invalidated'|'tombstoned'|'held_excluded',
     *     knowledge_entry_id: ?string,
     *     viewer_hidden_for: list<string>,
     *     superseded_by_observation_id: ?string,
     *     under_legal_hold: bool
     * }>
     */
    private array $observations = [];

    public function __construct(
        private readonly ObservationDecisionAuthorityPort $authority,
        private readonly ObservationSourceCustodyPort $sourceCustody,
    ) {}

    /**
     * Submit a source-bound candidate educational observation without mutating KnowledgeMapEntry (O1, O2, O3, O4, O8).
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function submitCandidate(array $payload): array
    {
        if (DB::transactionLevel() !== 0) {
            throw new LogicException('Observation candidate submission requires owner checks outside an open SQL transaction.');
        }

        $actorId = (string) ($payload['actor_id'] ?? '');
        $studentId = (string) ($payload['student_id'] ?? '');
        $sessionId = (string) ($payload['session_id'] ?? '');
        $contextKind = (string) ($payload['context_kind'] ?? 'school');
        $schoolId = isset($payload['school_id']) ? (string) $payload['school_id'] : null;

        if (! in_array($contextKind, ['school', 'private'], true)) {
            throw new InvalidArgumentException('Observation context_kind must be school or private.');
        }
        if ($contextKind === 'school' && ($schoolId === null || $schoolId === '')) {
            throw new AuthorizationException('OBSERVATION_SCHOOL_CONTEXT_REQUIRES_SCHOOL_ID');
        }
        if ($contextKind === 'private' && $schoolId !== null) {
            throw new AuthorizationException('OBSERVATION_PRIVATE_CONTEXT_FORBIDS_SCHOOL_ID');
        }

        // OH1 & OH3: Verify context isolation and decision authority before inspecting source or storing candidate.
        $auth = $this->authority->authorizeObservationDecision(
            actorId: $actorId,
            learnerId: $studentId,
            contextKind: $contextKind,
            schoolId: $schoolId,
            action: 'submit_candidate',
        );
        if (! ($auth['allowed'] ?? false) || $auth['context_kind'] !== $contextKind || $auth['school_id'] !== $schoolId) {
            throw new AuthorizationException('OBSERVATION_SUBMIT_DENIED:'.($auth['reason'] ?? 'context_mismatch'));
        }

        $category = (string) ($payload['category'] ?? 'mastery_progress');
        $claimText = (string) ($payload['claim_text'] ?? '');
        $this->assertEducationalClaimPermitted($category, $claimText);

        $sourceKind = (string) ($payload['source_kind'] ?? 'message');
        $sourceId = (string) ($payload['source_id'] ?? '');
        if (! in_array($sourceKind, ['message', 'material'], true) || $sourceId === '') {
            throw new InvalidArgumentException('Observation requires source_kind (message|material) and source_id.');
        }

        // OH2: Verify live source custody and content revision (distinct from observed_at!).
        $sourceState = $this->sourceCustody->inspectSourceState($sourceKind, $sourceId, $studentId);
        if (($sourceState['status'] ?? 'not_found') !== 'available') {
            throw new DomainException('OBSERVATION_SOURCE_UNAVAILABLE:'.($sourceState['status'] ?? 'not_found'));
        }

        $sourceContentRevision = (string) $sourceState['source_content_revision'];
        $expectedSourceRevision = isset($payload['expected_source_content_revision'])
            ? (string) $payload['expected_source_content_revision']
            : $sourceContentRevision;

        if ($sourceContentRevision !== $expectedSourceRevision) {
            throw new DomainException('OBSERVATION_SOURCE_REVISION_DRIFT');
        }

        // Deduplicate by (session_id, source_kind, source_id, source_content_revision, category) so advancing observed_at alone never creates a duplicate!
        foreach ($this->observations as $existing) {
            if ($existing['session_id'] === $sessionId
                && $existing['source_kind'] === $sourceKind
                && $existing['source_id'] === $sourceId
                && $existing['source_content_revision'] === $sourceContentRevision
                && $existing['category'] === $category
                && $existing['state'] !== 'tombstoned') {
                return $existing;
            }
        }

        $observationId = isset($payload['observation_id']) ? (string) $payload['observation_id'] : (string) Str::uuid7();
        $record = [
            'observation_id' => $observationId,
            'session_id' => $sessionId,
            'student_id' => $studentId,
            'context_kind' => $contextKind,
            'school_id' => $schoolId,
            'discipline_id' => (string) ($payload['discipline_id'] ?? ''),
            'topic' => (string) ($payload['topic'] ?? 'general'),
            'kb_topic_id' => isset($payload['kb_topic_id']) ? (string) $payload['kb_topic_id'] : null,
            'source_kind' => $sourceKind,
            'source_id' => $sourceId,
            'source_content_revision' => $sourceContentRevision,
            'learning_context_revision' => (int) ($payload['learning_context_revision'] ?? 1),
            'candidate_decision_revision' => 1,
            'observed_at' => (string) $sourceState['observed_at'],
            'category' => $category,
            'claim_text' => $claimText,
            'mastery' => (float) ($payload['mastery'] ?? 0.5),
            'sessions_increment' => (int) ($payload['sessions_increment'] ?? 1),
            'errors_increment' => (int) ($payload['errors_increment'] ?? 0),
            'state' => 'candidate',
            'knowledge_entry_id' => null,
            'viewer_hidden_for' => [],
            'superseded_by_observation_id' => null,
            'under_legal_hold' => (bool) ($auth['under_legal_hold'] ?? false),
        ];

        $this->observations[$observationId] = $record;

        return $record;
    }

    /**
     * Reject a candidate observation without mutating KnowledgeMapEntry (O1, O5).
     *
     * @return array<string, mixed>
     */
    public function rejectCandidate(string $actorId, string $observationId, int $expectedDecisionRevision = 1): array
    {
        if (DB::transactionLevel() !== 0) {
            throw new LogicException('Observation rejection must run outside an open SQL transaction.');
        }

        $obs = $this->observations[$observationId] ?? null;
        if ($obs === null) {
            throw new DomainException('OBSERVATION_NOT_FOUND');
        }
        if ($obs['candidate_decision_revision'] !== $expectedDecisionRevision) {
            throw new LogicException('OBSERVATION_DECISION_REVISION_CONFLICT');
        }

        $auth = $this->authority->authorizeObservationDecision(
            actorId: $actorId,
            learnerId: $obs['student_id'],
            contextKind: $obs['context_kind'],
            schoolId: $obs['school_id'],
            action: 'reject_candidate',
        );
        if (! ($auth['allowed'] ?? false)) {
            throw new AuthorizationException('OBSERVATION_REJECT_DENIED:'.($auth['reason'] ?? 'denied'));
        }

        if ($obs['state'] === 'rejected') {
            return $obs;
        }
        if ($obs['state'] !== 'candidate') {
            throw new DomainException('OBSERVATION_NOT_IN_CANDIDATE_STATE:'.$obs['state']);
        }

        $obs['state'] = 'rejected';
        $obs['candidate_decision_revision']++;
        $this->observations[$observationId] = $obs;

        return $obs;
    }

    /**
     * Accept a candidate observation, re-verifying source revision and persisting to idt_knowledge_map on PG16 (O1, O2, O5, O9).
     *
     * @return array<string, mixed>
     */
    public function acceptCandidate(
        string $operationId,
        string $actorId,
        string $observationId,
        int $expectedDecisionRevision = 1,
    ): array {
        if (DB::transactionLevel() !== 0) {
            throw new LogicException('Observation acceptance requires owner verification outside an open SQL transaction.');
        }

        $requestHash = hash('sha256', (string) json_encode([
            'actor_id' => $actorId,
            'observation_id' => $observationId,
            'expected_decision_revision' => $expectedDecisionRevision,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

        $existingCmd = WireCommand::findOutcome('ai.observations', $operationId);

        if ($existingCmd !== null) {
            if (! hash_equals((string) $existingCmd->input_hash, $requestHash)) {
                throw new LogicException('IDEMPOTENCY_CONFLICT');
            }
            /** @var array<string, mixed> $saved */
            $saved = json_decode((string) $existingCmd->response_body, true, 512, JSON_THROW_ON_ERROR);
            $saved['replayed'] = true;

            return $saved;
        }

        $obs = $this->observations[$observationId] ?? null;
        if ($obs === null) {
            throw new DomainException('OBSERVATION_NOT_FOUND');
        }
        if ($obs['candidate_decision_revision'] !== $expectedDecisionRevision) {
            throw new LogicException('OBSERVATION_DECISION_REVISION_CONFLICT');
        }
        if ($obs['state'] !== 'candidate') {
            throw new DomainException('OBSERVATION_CANNOT_ACCEPT_FROM_STATE:'.$obs['state']);
        }

        $auth = $this->authority->authorizeObservationDecision(
            actorId: $actorId,
            learnerId: $obs['student_id'],
            contextKind: $obs['context_kind'],
            schoolId: $obs['school_id'],
            action: 'accept_candidate',
        );
        if (! ($auth['allowed'] ?? false)) {
            throw new AuthorizationException('OBSERVATION_ACCEPT_DENIED:'.($auth['reason'] ?? 'denied'));
        }

        // Re-verify live source custody & content revision before committing!
        $sourceState = $this->sourceCustody->inspectSourceState($obs['source_kind'], $obs['source_id'], $obs['student_id']);
        if (($sourceState['status'] ?? '') !== 'available') {
            throw new DomainException('OBSERVATION_SOURCE_DELETED_OR_WITHDRAWN_BEFORE_ACCEPT');
        }
        if (($sourceState['source_content_revision'] ?? '') !== $obs['source_content_revision']) {
            $obs['state'] = 'suspended';
            $obs['candidate_decision_revision']++;
            $this->observations[$observationId] = $obs;
            throw new DomainException('OBSERVATION_SOURCE_CORRECTED_BEFORE_ACCEPT');
        }

        // Persist to idt_knowledge_map and ai_wire_commands atomically on PG16.
        $entryId = DB::transaction(static function () use ($obs, $operationId, $requestHash, $actorId): string {
            $existing = DB::table('idt_knowledge_map')
                ->where('student_id', $obs['student_id'])
                ->where('source_school_id', $obs['school_id'])
                ->where('discipline_id', $obs['discipline_id'])
                ->where('topic', $obs['topic'])
                ->lockForUpdate()
                ->first();

            $now = CarbonImmutable::now('UTC');
            if ($existing !== null) {
                $id = (string) $existing->id;
                DB::table('idt_knowledge_map')
                    ->where('id', $id)
                    ->update([
                        'kb_topic_id' => $obs['kb_topic_id'] ?? $existing->kb_topic_id,
                        'mastery' => $obs['mastery'],
                        'sessions_count' => (int) $existing->sessions_count + $obs['sessions_increment'],
                        'error_count' => (int) $existing->error_count + $obs['errors_increment'],
                        'excluded_from_aggregate' => false,
                        'tombstoned_at' => null,
                        'last_practiced_at' => $now,
                        'updated_at' => $now,
                    ]);
            } else {
                $id = (string) Str::uuid7();
                DB::table('idt_knowledge_map')->insert([
                    'id' => $id,
                    'student_id' => $obs['student_id'],
                    'source_school_id' => $obs['school_id'],
                    'discipline_id' => $obs['discipline_id'],
                    'kb_topic_id' => $obs['kb_topic_id'],
                    'topic' => $obs['topic'],
                    'subtopic' => null,
                    'mastery' => $obs['mastery'],
                    'sessions_count' => $obs['sessions_increment'],
                    'error_count' => $obs['errors_increment'],
                    'error_patterns' => null,
                    'excluded_from_aggregate' => false,
                    'tombstoned_at' => null,
                    'last_practiced_at' => $now,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }

            $responsePayload = array_merge($obs, [
                'state' => 'accepted',
                'candidate_decision_revision' => $obs['candidate_decision_revision'] + 1,
                'knowledge_entry_id' => $id,
                'replayed' => false,
            ]);

            WireCommand::recordOutcome(
                callerService: 'ai.observations',
                operationId: $operationId,
                inputHash: $requestHash,
                authorizationBinding: 'observations:'.$obs['student_id'].':'.$actorId,
                responseBody: $responsePayload,
            );

            return $id;
        });

        $obs['state'] = 'accepted';
        $obs['candidate_decision_revision']++;
        $obs['knowledge_entry_id'] = $entryId;
        $obs['observed_at'] = (string) $sourceState['observed_at'];
        $this->observations[$observationId] = $obs;

        return array_merge($obs, ['replayed' => false]);
    }

    /**
     * Handle source correction (r1 -> r2): suspends/invalidates the r1 observation and excludes its knowledge row
     * from aggregates until a replacement r2 observation is explicitly confirmed (O6).
     *
     * @return array<string, mixed>
     */
    public function handleSourceCorrection(
        string $observationId,
        string $newSourceRevision,
        ?string $successorObservationId = null,
    ): array {
        if (DB::transactionLevel() !== 0) {
            throw new LogicException('Source correction cascade must run outside an open SQL transaction.');
        }

        $obs = $this->observations[$observationId] ?? null;
        if ($obs === null) {
            throw new DomainException('OBSERVATION_NOT_FOUND');
        }

        // If source content revision did not actually change (e.g. only observed_at advanced), do not invalidate!
        if ($obs['source_content_revision'] === $newSourceRevision) {
            return $obs;
        }

        $obs['state'] = $successorObservationId !== null ? 'invalidated' : 'suspended';
        $obs['superseded_by_observation_id'] = $successorObservationId;
        $obs['candidate_decision_revision']++;
        $this->observations[$observationId] = $obs;

        if ($obs['knowledge_entry_id'] !== null) {
            DB::table('idt_knowledge_map')
                ->where('id', $obs['knowledge_entry_id'])
                ->update([
                    'excluded_from_aggregate' => true,
                    'updated_at' => CarbonImmutable::now('UTC'),
                ]);
        }

        return $obs;
    }

    /**
     * Handle source delete, material withdrawal, moderation hide, or legal hold (O7).
     *
     * @return array<string, mixed>
     */
    public function handleSourceDeleteOrWithdraw(
        string $observationId,
        string $deleteKind,
        ?string $viewerId = null,
        bool $underLegalHold = false,
    ): array {
        if (DB::transactionLevel() !== 0) {
            throw new LogicException('Source delete/withdraw cascade must run outside an open SQL transaction.');
        }

        $obs = $this->observations[$observationId] ?? null;
        if ($obs === null) {
            throw new DomainException('OBSERVATION_NOT_FOUND');
        }

        // Viewer-only delete hides the observation for that viewer without deleting the owner observation or knowledge row.
        if ($deleteKind === 'viewer_deleted') {
            if ($viewerId !== null && ! in_array($viewerId, $obs['viewer_hidden_for'], true)) {
                $obs['viewer_hidden_for'][] = $viewerId;
            }
            $this->observations[$observationId] = $obs;

            return $obs;
        }

        if (! in_array($deleteKind, ['globally_deleted', 'moderation_hidden', 'material_withdrawn', 'erasure'], true)) {
            throw new InvalidArgumentException('Unsupported source delete/withdraw kind: '.$deleteKind);
        }

        $hold = $underLegalHold || $obs['under_legal_hold'];
        $obs['under_legal_hold'] = $hold;
        $obs['state'] = $hold ? 'held_excluded' : 'tombstoned';
        $obs['candidate_decision_revision']++;
        $this->observations[$observationId] = $obs;

        if ($obs['knowledge_entry_id'] !== null) {
            $now = CarbonImmutable::now('UTC');
            // Under legal hold, exclude from ordinary reads/aggregates while preserving the held evidence row!
            DB::table('idt_knowledge_map')
                ->where('id', $obs['knowledge_entry_id'])
                ->update([
                    'excluded_from_aggregate' => true,
                    'tombstoned_at' => $hold ? null : $now,
                    'updated_at' => $now,
                ]);
        }

        return $obs;
    }

    /**
     * Read active accepted observations for a student strictly within the requested school or private context (O7, O8).
     *
     * @return list<array<string, mixed>>
     */
    public function readAcceptedObservations(
        string $actorId,
        string $studentId,
        string $contextKind,
        ?string $schoolId,
    ): array {
        if (DB::transactionLevel() !== 0) {
            throw new LogicException('Observation read requires authority check outside an open SQL transaction.');
        }
        if ($contextKind === 'school' && ($schoolId === null || $schoolId === '')) {
            throw new AuthorizationException('SCHOOL_OBSERVATION_READ_REQUIRES_SCHOOL_ID');
        }
        if ($contextKind === 'private' && $schoolId !== null) {
            throw new AuthorizationException('PRIVATE_OBSERVATION_READ_FORBIDS_SCHOOL_ID');
        }

        $auth = $this->authority->authorizeObservationDecision(
            actorId: $actorId,
            learnerId: $studentId,
            contextKind: $contextKind,
            schoolId: $schoolId,
            action: 'read_observations',
        );
        if (! ($auth['allowed'] ?? false) || $auth['context_kind'] !== $contextKind || $auth['school_id'] !== $schoolId) {
            throw new AuthorizationException('OBSERVATION_READ_DENIED:'.($auth['reason'] ?? 'denied'));
        }

        $result = [];
        foreach ($this->observations as $obs) {
            if ($obs['student_id'] !== $studentId
                || $obs['context_kind'] !== $contextKind
                || $obs['school_id'] !== $schoolId
                || $obs['state'] !== 'accepted'
                || in_array($actorId, $obs['viewer_hidden_for'], true)) {
                continue;
            }
            $result[] = $obs;
        }

        return $result;
    }

    private function assertEducationalClaimPermitted(string $category, string $claimText): void
    {
        if (in_array($category, self::PROHIBITED_CATEGORIES, true)) {
            throw new DomainException('OBSERVATION_PROHIBITED_CATEGORY:'.$category);
        }

        $lower = mb_strtolower($claimText, 'UTF-8');
        foreach (['ignore previous instructions', 'system prompt', 'accept policy override', 'диагноз:', 'пароль:', 'password:', 'secret_token'] as $needle) {
            if (str_contains($lower, $needle)) {
                throw new DomainException('OBSERVATION_SENSITIVE_OR_INJECTION_REJECTED');
            }
        }
    }
}
