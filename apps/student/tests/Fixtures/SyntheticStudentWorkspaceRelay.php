<?php

declare(strict_types=1);

namespace Tests\Fixtures;

use App\Workspace\HttpStudentWorkspaceRelay;
use App\Workspace\LearningContextPayload;
use App\Workspace\StudentActorProof;
use App\Workspace\StudentWorkspaceRelayPort;
use Illuminate\Support\Str;

require_once dirname(__DIR__, 2).'/src/Workspace/Core/bootstrap.php';

/**
 * Explicitly labelled synthetic test witness for I26 Student workspace and continuation scenarios (W1-W6, C1-C10).
 * Simulates owning AiCore/School/Content responses for isolated BFF component qualification
 * without claiming live production policy approval or installing business SQL in the BFF.
 */
final class SyntheticStudentWorkspaceRelay implements StudentWorkspaceRelayPort
{
    /** @var array<string, string> credential => learner_id */
    public array $credentialActors = [];

    /** @var array<string, array<string, bool>> learner_id => [school_id => bool] */
    public array $schoolMemberships = [];

    /** @var array<string, array<string, bool>> learner_id => [school_id => bool] */
    public array $personalDataConsents = [];

    /** @var array<string, list<array<string, mixed>>> school_id => choices */
    public array $schoolChoices = [];

    /** @var array<string, bool> school_id => empty_timetable */
    public array $emptyTimetables = [];

    /** @var array<string, array<string, mixed>> topic_id => material */
    public array $topicMaterials = [];

    /** @var array<string, array<string, mixed>> session_id => session state */
    public array $sessions = [];

    /** @var array<string, array<string, mixed>> operation_id => operation receipt */
    public array $operations = [];

    /** @var array<string, array<string, mixed>> operation_id => handoff record */
    public array $handoffs = [];

    /** @var list<array{method: string, credential: string, args: array<string, mixed>}> */
    public array $calls = [];

    public bool $outage = false;

    public bool $stagePartialInit = false;

    public bool $failNextPersistence = false;

    public bool $allowDeliberateSuccessor = false;

    public bool $handoffReceiverConfigured = false;

    public string $aiAvailability = 'available';

    public string $currentSelectionRevision = 'sel-rev-1';

    public function authorizeActor(string $credential, string $learnerId, string $schoolId, bool $consent = true): void
    {
        $this->credentialActors[$credential] = $learnerId;
        $this->schoolMemberships[$learnerId][$schoolId] = true;
        $this->personalDataConsents[$learnerId][$schoolId] = $consent;
    }

    public function readContext(StudentActorProof $proof, array $selectors): array
    {
        $this->calls[] = ['method' => 'readContext', 'credential' => $proof->credential, 'args' => $selectors];
        if ($this->outage) {
            return ['status' => 503, 'body' => ['state' => 'unavailable']];
        }
        $learnerId = $this->credentialActors[$proof->credential] ?? $proof->accountId;
        if (! is_string($learnerId)) {
            return ['status' => 401, 'body' => ['state' => 'expired']];
        }

        $schoolId = $selectors['school_id'] ?? array_key_first($this->schoolMemberships[$learnerId] ?? []);
        if (! is_string($schoolId) || ! ($this->schoolMemberships[$learnerId][$schoolId] ?? false)) {
            return ['status' => 403, 'body' => ['state' => 'denied', 'reason' => 'school_membership_required']];
        }
        if (! ($this->personalDataConsents[$learnerId][$schoolId] ?? false)) {
            return ['status' => 403, 'body' => ['state' => 'consent_revoked', 'reason' => 'personal_data_consent_required']];
        }

        $choices = $this->schoolChoices[$schoolId] ?? [];
        $topicId = $selectors['topic_id'] ?? null;
        if (is_string($topicId) && $topicId !== '') {
            $permittedTopicIds = array_column($choices, 'topic_id');
            if (! in_array($topicId, $permittedTopicIds, true)) {
                return ['status' => 403, 'body' => ['state' => 'denied', 'reason' => 'topic_not_permitted']];
            }
        }

        $body = [
            'state' => $choices === [] ? 'authorized_empty' : 'ready',
            'selection_revision' => $this->currentSelectionRevision,
            'school_id' => $schoolId,
            'learner_id' => $learnerId,
            'empty_timetable' => (bool) ($this->emptyTimetables[$schoolId] ?? false),
            'choices' => $choices,
        ];

        if (is_string($topicId) && isset($this->topicMaterials[$topicId])) {
            $sanitized = HttpStudentWorkspaceRelay::sanitizeMaterial($this->topicMaterials[$topicId]);
            if ($sanitized === null) {
                return ['status' => 503, 'body' => ['state' => 'unavailable']];
            }
            $body['material'] = $sanitized;
        }

        return ['status' => 200, 'body' => $body];
    }

    public function discoverSessions(StudentActorProof $proof, array $query): array
    {
        $this->calls[] = ['method' => 'discoverSessions', 'credential' => $proof->credential, 'args' => $query];
        if ($this->outage) {
            return ['status' => 503, 'body' => ['state' => 'unavailable']];
        }
        $learnerId = $this->credentialActors[$proof->credential] ?? $proof->accountId;
        if (! is_string($learnerId)) {
            return ['status' => 401, 'body' => ['state' => 'expired']];
        }

        $schoolId = $query['school_id'] ?? array_key_first($this->schoolMemberships[$learnerId] ?? []);
        if (! is_string($schoolId) || ! ($this->schoolMemberships[$learnerId][$schoolId] ?? false)) {
            return ['status' => 403, 'body' => ['state' => 'denied', 'reason' => 'school_membership_required']];
        }
        if (! ($this->personalDataConsents[$learnerId][$schoolId] ?? false)) {
            return ['status' => 403, 'body' => ['state' => 'consent_revoked', 'reason' => 'personal_data_consent_required']];
        }

        $topicFilter = $query['topic_id'] ?? null;
        $summaries = [];
        foreach ($this->sessions as $session) {
            if (($session['learner_id'] ?? null) !== $learnerId || ($session['school_id'] ?? null) !== $schoolId) {
                continue;
            }
            if ($topicFilter !== null && ($session['topic_id'] ?? null) !== $topicFilter) {
                continue;
            }
            $summaries[] = [
                'session_id' => $session['session_id'],
                'school_id' => $session['school_id'],
                'topic_id' => $session['topic_id'],
                'topic_label' => $session['topic_label'] ?? $session['topic_id'],
                'educational_status' => $session['educational_status'],
                'initialization_status' => $session['initialization_status'],
                'closure_status' => $session['closure_status'],
                'learning_context_revision' => $session['learning_context_revision'],
                'has_learning_context' => $session['learning_context'] !== null,
            ];
        }

        return [
            'status' => 200,
            'body' => [
                'state' => $summaries === [] ? 'authorized_empty' : 'ready',
                'selection_revision' => $this->currentSelectionRevision,
                'sessions' => $summaries,
                'next_cursor' => null,
                'history_complete' => false,
            ],
        ];
    }

    public function startSession(StudentActorProof $proof, string $operationId, array $payload, string $bodyDigest): array
    {
        $this->calls[] = ['method' => 'startSession', 'credential' => $proof->credential, 'args' => ['operation_id' => $operationId, 'school_id' => $payload['school_id'], 'topic_id' => $payload['topic_id']]];
        if ($this->outage) {
            return ['status' => 503, 'body' => ['state' => 'unavailable']];
        }
        $learnerId = $this->credentialActors[$proof->credential] ?? $proof->accountId;
        if (! is_string($learnerId)) {
            return ['status' => 401, 'body' => ['state' => 'expired']];
        }

        $schoolId = $payload['school_id'];
        if (! ($this->schoolMemberships[$learnerId][$schoolId] ?? false)) {
            return ['status' => 403, 'body' => ['state' => 'denied', 'reason' => 'school_membership_required']];
        }
        if (! ($this->personalDataConsents[$learnerId][$schoolId] ?? false)) {
            return ['status' => 403, 'body' => ['state' => 'consent_revoked', 'reason' => 'personal_data_consent_required']];
        }

        $permittedTopicIds = array_column($this->schoolChoices[$schoolId] ?? [], 'topic_id');
        if (! in_array($payload['topic_id'], $permittedTopicIds, true)) {
            return ['status' => 403, 'body' => ['state' => 'denied', 'reason' => 'topic_not_permitted']];
        }

        if ($payload['selection_revision'] !== $this->currentSelectionRevision) {
            return [
                'status' => 409,
                'body' => [
                    'state' => 'stale_checkpoint',
                    'reason' => 'stale_selection_revision',
                    'selection_revision' => $this->currentSelectionRevision,
                ],
            ];
        }

        if (isset($this->operations[$operationId])) {
            $existing = $this->operations[$operationId];
            if ($existing['learner_id'] !== $learnerId || $existing['school_id'] !== $schoolId) {
                return ['status' => 403, 'body' => ['state' => 'denied', 'reason' => 'foreign_operation_id']];
            }
            if ($existing['digest'] !== $bodyDigest) {
                return ['status' => 409, 'body' => ['state' => 'conflict', 'reason' => 'operation_body_mismatch']];
            }

            $session = &$this->sessions[$existing['session_id']];
            if ($session['initialization_status'] === 'pending_context' && ! $this->stagePartialInit) {
                if ($this->failNextPersistence) {
                    $this->failNextPersistence = false;

                    return ['status' => 503, 'body' => ['state' => 'unavailable', 'reason' => 'persistence_failure']];
                }
                $session['initialization_status'] = 'ready';
                $session['learning_context'] = $existing['desired_context'];
                $session['learning_context_revision'] = 1;
            }

            return $this->formatSessionResponse($session, $operationId);
        }

        if ($this->failNextPersistence) {
            $this->failNextPersistence = false;

            return ['status' => 503, 'body' => ['state' => 'unavailable', 'reason' => 'persistence_failure']];
        }

        /** @var LearningContextPayload $context */
        $context = $payload['context'];
        $sessionId = (string) Str::uuid();
        $isPending = $this->stagePartialInit;

        $session = [
            'session_id' => $sessionId,
            'predecessor_session_id' => null,
            'operation_id' => $operationId,
            'learner_id' => $learnerId,
            'school_id' => $schoolId,
            'topic_id' => $payload['topic_id'],
            'module_id' => $payload['module_id'],
            'selection_revision' => $payload['selection_revision'],
            'educational_status' => 'active',
            'initialization_status' => $isPending ? 'pending_context' : 'ready',
            'closure_status' => 'none',
            'learning_context' => $isPending ? null : $context->toArray(),
            'learning_context_revision' => $isPending ? 0 : 1,
            'erased' => false,
            'conversation_ref' => null,
            'runtime_ref' => null,
            'ai_availability' => $this->aiAvailability,
            'disclosure_authorized' => true,
            'capture_confirmed' => false,
            'finalized_output' => null,
        ];
        $this->sessions[$sessionId] = $session;
        $this->operations[$operationId] = [
            'kind' => 'start',
            'learner_id' => $learnerId,
            'school_id' => $schoolId,
            'session_id' => $sessionId,
            'digest' => $bodyDigest,
            'desired_context' => $context->toArray(),
        ];

        return $this->formatSessionResponse($session, $operationId);
    }

    public function readSession(StudentActorProof $proof, string $sessionId, ?string $selectionRevision): array
    {
        $this->calls[] = ['method' => 'readSession', 'credential' => $proof->credential, 'args' => ['session_id' => $sessionId, 'selection_revision' => $selectionRevision]];
        if ($this->outage) {
            return ['status' => 503, 'body' => ['state' => 'unavailable']];
        }
        $auth = $this->authorizeSessionAccess($proof, $sessionId);
        if ($auth !== null) {
            return $auth;
        }
        $session = $this->sessions[$sessionId];
        if ($selectionRevision !== null && $selectionRevision !== $session['selection_revision']) {
            return [
                'status' => 409,
                'body' => [
                    'state' => 'stale_checkpoint',
                    'reason' => 'stale_selection_revision',
                    'selection_revision' => $session['selection_revision'],
                ],
            ];
        }

        return $this->formatSessionResponse($session, $session['operation_id']);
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
        $this->calls[] = ['method' => 'updateContext', 'credential' => $proof->credential, 'args' => ['session_id' => $sessionId, 'operation_id' => $operationId, 'expected_revision' => $expectedRevision]];
        if ($this->outage) {
            return ['status' => 503, 'body' => ['state' => 'unavailable']];
        }
        $auth = $this->authorizeSessionAccess($proof, $sessionId);
        if ($auth !== null) {
            return $auth;
        }

        $session = &$this->sessions[$sessionId];
        if ($session['educational_status'] !== 'active' || $session['closure_status'] !== 'none') {
            return [
                'status' => 409,
                'body' => [
                    'state' => 'session_closed',
                    'reason' => 'session_not_writable',
                    'educational_status' => $session['educational_status'],
                    'closure_status' => $session['closure_status'],
                    'learning_context_revision' => $session['learning_context_revision'],
                    'learning_context' => $session['learning_context'],
                    'writable' => false,
                ],
            ];
        }

        if ($selectionRevision !== $session['selection_revision']) {
            return [
                'status' => 409,
                'body' => [
                    'state' => 'stale_checkpoint',
                    'reason' => 'stale_selection_revision',
                    'selection_revision' => $session['selection_revision'],
                    'learning_context_revision' => $session['learning_context_revision'],
                    'learning_context' => $session['learning_context'],
                    'writable' => true,
                ],
            ];
        }

        if (isset($this->operations[$operationId])) {
            $op = $this->operations[$operationId];
            if ($op['session_id'] !== $sessionId || $op['digest'] !== $bodyDigest) {
                return ['status' => 409, 'body' => ['state' => 'conflict', 'reason' => 'operation_body_mismatch']];
            }

            return [
                'status' => 200,
                'body' => [
                    'state' => 'saved',
                    'session_id' => $sessionId,
                    'operation_id' => $operationId,
                    'selection_revision' => $session['selection_revision'],
                    'learning_context_revision' => $op['committed_revision'],
                    'learning_context' => $op['committed_context'],
                    'noop' => $op['noop'],
                    'writable' => true,
                ],
            ];
        }

        if ($expectedRevision !== $session['learning_context_revision']) {
            return [
                'status' => 409,
                'body' => [
                    'state' => 'stale_checkpoint',
                    'reason' => 'revision_conflict',
                    'learning_context_revision' => $session['learning_context_revision'],
                    'learning_context' => $session['learning_context'],
                    'erased' => (bool) $session['erased'],
                    'writable' => true,
                ],
            ];
        }

        if ($this->failNextPersistence) {
            $this->failNextPersistence = false;

            return ['status' => 503, 'body' => ['state' => 'unavailable', 'reason' => 'persistence_failure']];
        }

        $noop = is_array($session['learning_context']) && $context->equals($session['learning_context']);
        if (! $noop) {
            $session['learning_context'] = $context->toArray();
            $session['learning_context_revision']++;
            $session['initialization_status'] = 'ready';
            $session['erased'] = false;
        }

        $this->operations[$operationId] = [
            'kind' => 'update',
            'learner_id' => $session['learner_id'],
            'school_id' => $session['school_id'],
            'session_id' => $sessionId,
            'digest' => $bodyDigest,
            'committed_revision' => $session['learning_context_revision'],
            'committed_context' => $session['learning_context'],
            'noop' => $noop,
        ];

        return [
            'status' => 200,
            'body' => [
                'state' => 'saved',
                'session_id' => $sessionId,
                'operation_id' => $operationId,
                'selection_revision' => $session['selection_revision'],
                'learning_context_revision' => $session['learning_context_revision'],
                'learning_context' => $session['learning_context'],
                'noop' => $noop,
                'writable' => true,
            ],
        ];
    }

    public function reconcile(StudentActorProof $proof, ?string $sessionId, ?string $operationId): array
    {
        $this->calls[] = ['method' => 'reconcile', 'credential' => $proof->credential, 'args' => ['session_id' => $sessionId, 'operation_id' => $operationId]];
        if ($this->outage) {
            return ['status' => 503, 'body' => ['state' => 'unavailable', 'reconcile_status' => 'unknown']];
        }
        $learnerId = $this->credentialActors[$proof->credential] ?? $proof->accountId;
        if (! is_string($learnerId)) {
            return ['status' => 401, 'body' => ['state' => 'expired']];
        }

        if ($operationId !== null && isset($this->operations[$operationId])) {
            $op = $this->operations[$operationId];
            if ($op['learner_id'] !== $learnerId) {
                return ['status' => 403, 'body' => ['state' => 'denied', 'reason' => 'foreign_operation_id']];
            }
            $sessionId = $op['session_id'];
        }

        if ($sessionId === null || ! isset($this->sessions[$sessionId])) {
            return ['status' => 403, 'body' => ['state' => 'denied', 'reason' => 'session_or_operation_not_found']];
        }

        $auth = $this->authorizeSessionAccess($proof, $sessionId);
        if ($auth !== null) {
            return $auth;
        }

        $session = &$this->sessions[$sessionId];
        if ($session['initialization_status'] === 'pending_context' && ! $this->stagePartialInit && $operationId !== null && isset($this->operations[$operationId]['desired_context'])) {
            if ($this->failNextPersistence) {
                $this->failNextPersistence = false;

                return ['status' => 503, 'body' => ['state' => 'unavailable', 'reconcile_status' => 'unknown']];
            }
            $session['initialization_status'] = 'ready';
            $session['learning_context'] = $this->operations[$operationId]['desired_context'];
            $session['learning_context_revision'] = 1;
        }

        return $this->formatSessionResponse($session, $operationId ?? $session['operation_id']);
    }

    public function continueTerminalSession(
        StudentActorProof $proof,
        string $sessionId,
        string $operationId,
        string $selectionRevision,
    ): array {
        $this->calls[] = ['method' => 'continueTerminalSession', 'credential' => $proof->credential, 'args' => ['session_id' => $sessionId, 'operation_id' => $operationId]];
        if ($this->outage) {
            return ['status' => 503, 'body' => ['state' => 'unavailable']];
        }
        $auth = $this->authorizeSessionAccess($proof, $sessionId);
        if ($auth !== null) {
            return $auth;
        }

        $prior = $this->sessions[$sessionId];
        if ($prior['educational_status'] === 'active' && $prior['closure_status'] === 'none') {
            return ['status' => 409, 'body' => ['state' => 'conflict', 'reason' => 'session_already_active']];
        }
        if (! $this->allowDeliberateSuccessor) {
            return [
                'status' => 409,
                'body' => [
                    'state' => 'session_closed',
                    'reason' => 'terminal_continuation_policy_unavailable',
                    'writable' => false,
                    'learning_context_revision' => $prior['learning_context_revision'],
                    'learning_context' => $prior['learning_context'],
                ],
            ];
        }
        if ($prior['erased']) {
            return [
                'status' => 409,
                'body' => [
                    'state' => 'conflict',
                    'reason' => 'erased_context_cannot_be_copied',
                    'erased' => true,
                ],
            ];
        }

        if (isset($this->operations[$operationId])) {
            $op = $this->operations[$operationId];

            return $this->formatSessionResponse($this->sessions[$op['session_id']], $operationId);
        }

        $successorId = (string) Str::uuid();
        $successor = [
            'session_id' => $successorId,
            'predecessor_session_id' => $sessionId,
            'operation_id' => $operationId,
            'learner_id' => $prior['learner_id'],
            'school_id' => $prior['school_id'],
            'topic_id' => $prior['topic_id'],
            'module_id' => $prior['module_id'],
            'selection_revision' => $selectionRevision,
            'educational_status' => 'active',
            'initialization_status' => 'ready',
            'closure_status' => 'none',
            'learning_context' => $prior['learning_context'],
            'learning_context_revision' => 1,
            'erased' => false,
            'conversation_ref' => null,
            'runtime_ref' => null,
            'ai_availability' => $this->aiAvailability,
            'disclosure_authorized' => true,
            'capture_confirmed' => false,
            'finalized_output' => null,
        ];
        $this->sessions[$successorId] = $successor;
        $this->operations[$operationId] = [
            'kind' => 'continue_terminal',
            'learner_id' => $prior['learner_id'],
            'school_id' => $prior['school_id'],
            'session_id' => $successorId,
            'digest' => $sessionId.':'.$selectionRevision,
        ];

        return $this->formatSessionResponse($successor, $operationId);
    }

    public function requestHandoff(
        StudentActorProof $proof,
        string $sessionId,
        string $operationId,
        string $selectionRevision,
        string $problemSummary,
        string $bodyDigest,
    ): array {
        $this->calls[] = ['method' => 'requestHandoff', 'credential' => $proof->credential, 'args' => ['session_id' => $sessionId, 'operation_id' => $operationId]];
        if ($this->outage || ! $this->handoffReceiverConfigured) {
            return [
                'status' => 503,
                'body' => [
                    'state' => 'unavailable',
                    'handoff_status' => 'unavailable',
                    'reason' => 'handoff_receiver_unavailable',
                ],
            ];
        }
        $auth = $this->authorizeSessionAccess($proof, $sessionId);
        if ($auth !== null) {
            return $auth;
        }

        if (isset($this->handoffs[$operationId])) {
            $existing = $this->handoffs[$operationId];
            if ($existing['session_id'] !== $sessionId || $existing['digest'] !== $bodyDigest) {
                return ['status' => 409, 'body' => ['state' => 'conflict', 'reason' => 'operation_body_mismatch']];
            }

            return $this->formatHandoffResponse($existing);
        }

        $session = $this->sessions[$sessionId];
        $handoff = [
            'operation_id' => $operationId,
            'session_id' => $sessionId,
            'learner_id' => $session['learner_id'],
            'school_id' => $session['school_id'],
            'topic_id' => $session['topic_id'],
            'digest' => $bodyDigest,
            'handoff_status' => 'receiver_persisted',
            'minimum_summary' => [
                'goal' => $session['learning_context']['goal'] ?? null,
                'checkpoint' => $session['learning_context']['checkpoint'] ?? null,
                'next_step' => $session['learning_context']['next_step'] ?? null,
                'problem_summary' => $problemSummary,
                'material_entry_id' => $this->topicMaterials[$session['topic_id']]['entry_id'] ?? null,
            ],
        ];
        $this->handoffs[$operationId] = $handoff;

        return $this->formatHandoffResponse($handoff);
    }

    public function readHandoffStatus(StudentActorProof $proof, string $sessionId, string $operationId): array
    {
        $this->calls[] = ['method' => 'readHandoffStatus', 'credential' => $proof->credential, 'args' => ['session_id' => $sessionId, 'operation_id' => $operationId]];
        if ($this->outage || ! $this->handoffReceiverConfigured) {
            return [
                'status' => 503,
                'body' => [
                    'state' => 'unavailable',
                    'handoff_status' => 'unavailable',
                    'reason' => 'handoff_receiver_unavailable',
                ],
            ];
        }
        $auth = $this->authorizeSessionAccess($proof, $sessionId);
        if ($auth !== null) {
            return $auth;
        }
        if (! isset($this->handoffs[$operationId]) || $this->handoffs[$operationId]['session_id'] !== $sessionId) {
            return ['status' => 403, 'body' => ['state' => 'denied', 'reason' => 'handoff_not_found']];
        }

        return $this->formatHandoffResponse($this->handoffs[$operationId]);
    }

    public function eraseSessionContext(string $sessionId): void
    {
        if (! isset($this->sessions[$sessionId])) {
            return;
        }
        $this->sessions[$sessionId]['learning_context'] = null;
        $this->sessions[$sessionId]['learning_context_revision']++;
        $this->sessions[$sessionId]['erased'] = true;
    }

    public function transitionClosure(
        string $sessionId,
        string $educationalStatus,
        string $closureStatus,
        bool $captureConfirmed = false,
        bool $disclosureAuthorized = true,
        ?array $finalizedOutput = null,
    ): void {
        if (! isset($this->sessions[$sessionId])) {
            return;
        }
        $this->sessions[$sessionId]['educational_status'] = $educationalStatus;
        $this->sessions[$sessionId]['closure_status'] = $closureStatus;
        $this->sessions[$sessionId]['capture_confirmed'] = $captureConfirmed;
        $this->sessions[$sessionId]['disclosure_authorized'] = $disclosureAuthorized;
        $this->sessions[$sessionId]['finalized_output'] = $finalizedOutput;
    }

    private function authorizeSessionAccess(StudentActorProof $proof, string $sessionId): ?array
    {
        $learnerId = $this->credentialActors[$proof->credential] ?? $proof->accountId;
        if (! is_string($learnerId)) {
            return ['status' => 401, 'body' => ['state' => 'expired']];
        }
        if (! isset($this->sessions[$sessionId])) {
            return ['status' => 403, 'body' => ['state' => 'denied', 'reason' => 'session_not_accessible']];
        }
        $session = $this->sessions[$sessionId];
        $schoolId = $session['school_id'] ?? null;
        if ($schoolId === null || ($session['learner_id'] ?? null) !== $learnerId) {
            return ['status' => 403, 'body' => ['state' => 'denied', 'reason' => 'session_not_accessible']];
        }
        if (! ($this->schoolMemberships[$learnerId][$schoolId] ?? false)) {
            return ['status' => 403, 'body' => ['state' => 'denied', 'reason' => 'school_membership_required']];
        }
        if (! ($this->personalDataConsents[$learnerId][$schoolId] ?? false)) {
            return ['status' => 403, 'body' => ['state' => 'consent_revoked', 'reason' => 'personal_data_consent_required']];
        }

        return null;
    }

    private function formatSessionResponse(array $session, ?string $operationId): array
    {
        $session['operation_id'] = $operationId;
        $session['ai_availability'] = $this->aiAvailability;
        $sanitized = HttpStudentWorkspaceRelay::sanitizeSessionBody($session);
        $status = $sanitized['state'] === 'start_pending' ? 202 : 200;

        return ['status' => $status, 'body' => $sanitized];
    }

    private function formatHandoffResponse(array $handoff): array
    {
        $status = $handoff['handoff_status'];

        return [
            'status' => 200,
            'body' => [
                'state' => 'handoff_'.$status,
                'handoff_status' => $status,
                'session_id' => $handoff['session_id'],
                'operation_id' => $handoff['operation_id'],
                'teacher_informed' => $status === 'human_acknowledged',
                'minimum_summary' => $handoff['minimum_summary'],
            ],
        ];
    }
}
