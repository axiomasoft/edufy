<?php

declare(strict_types=1);

namespace Tests\Fixtures;

use App\Workspace\StudentActorProof;
use App\Workspace\StudentAssistedProcessRelayPort;

require_once dirname(__DIR__, 2).'/src/Workspace/Core/bootstrap.php';

/**
 * SYNTHETIC test witness for Student BFF package-assisted parent and school process views and confirmed actions (P10 / I34, I45).
 */
final class SyntheticStudentAssistedProcessRelay implements StudentAssistedProcessRelayPort
{
    public const string WITNESS_KIND = 'SYNTHETIC_STUDENT_ASSISTED_PROCESS_P10_WITNESS';

    public bool $injectLeakedFields = false;

    public string $viewState = 'ready';

    public int $readCalls = 0;

    public int $confirmCalls = 0;

    public array $lastActionPayload = [];

    /** @var array<string, array{actor_id: string, school_id: string, audience: string, student_ids: list<string>, consent: bool, confirmable: bool, hold_active: bool}> */
    public array $actors = [];

    /** @var array<string, array<string, mixed>> */
    public array $processes = [];

    /** @var array<string, array{status: int, body: array<string, mixed>, digest: string}> */
    public array $operations = [];

    /**
     * @param  list<string>  $studentIds
     */
    public function authorizeActor(
        string $credential,
        string $actorId,
        string $schoolId,
        string $audience,
        array $studentIds = [],
        bool $consent = true,
        bool $confirmable = true,
        bool $holdActive = false,
    ): void {
        $this->actors[$credential] = [
            'actor_id' => $actorId,
            'school_id' => $schoolId,
            'audience' => $audience,
            'student_ids' => $studentIds,
            'consent' => $consent,
            'confirmable' => $confirmable,
            'hold_active' => $holdActive,
        ];
    }

    /**
     * @param  array<string, mixed>  $facts
     */
    public function seedProcess(
        string $processId,
        string $schoolId,
        string $processKind,
        string $factRevision,
        array $facts = [],
    ): void {
        $this->processes[$processId] = [
            'process_id' => $processId,
            'school_id' => $schoolId,
            'process_kind' => $processKind,
            'fact_revision' => $factRevision,
            'facts' => $facts,
        ];
    }

    public function readAssistedProcessView(
        StudentActorProof $proof,
        string $processId,
        string $schoolId,
        string $processKind,
        string $audience,
        ?string $studentId = null,
        ?string $factRevision = null,
    ): array {
        $this->readCalls++;
        $actor = $this->actors[$proof->credential] ?? null;
        if ($actor === null) {
            return ['status' => 401, 'body' => ['state' => 'expired']];
        }
        if ($actor['school_id'] !== $schoolId || $actor['audience'] !== $audience) {
            return ['status' => 403, 'body' => ['state' => 'denied', 'reason' => 'audience_or_school_mismatch']];
        }
        if (! $actor['consent']) {
            return ['status' => 403, 'body' => ['state' => 'consent_revoked', 'reason' => 'personal_data_consent_required']];
        }
        if ($audience === 'parent' && ($studentId === null || ! in_array($studentId, $actor['student_ids'], true))) {
            return ['status' => 403, 'body' => ['state' => 'denied', 'reason' => 'guardian_student_visibility_denied']];
        }

        $process = $this->processes[$processId] ?? null;
        if ($process === null || $process['school_id'] !== $schoolId || $process['process_kind'] !== $processKind) {
            return ['status' => 403, 'body' => ['state' => 'denied', 'reason' => 'process_not_found_or_foreign']];
        }

        $minimizedFacts = $process['facts'];
        unset(
            $minimizedFacts['internal_teacher_note'],
            $minimizedFacts['peer_comparison_ranking'],
            $minimizedFacts['other_students_grades'],
        );

        $confirmable = $actor['confirmable'] && ! $actor['hold_active'];

        $body = [
            'state' => $this->viewState,
            'process_id' => $processId,
            'process_kind' => $processKind,
            'audience' => $audience,
            'student_id' => $studentId,
            'fact_revision' => $factRevision ?? $process['fact_revision'],
            'confirmable' => $confirmable,
            'hold_active' => $actor['hold_active'],
            'data_minimized' => true,
            'explanation_text' => "Объяснение процесса [{$processKind}] по ревизии {$process['fact_revision']}",
            'proposal' => [
                'facts' => $minimizedFacts,
                'suggested_action' => "confirm:{$processKind}",
            ],
            'witness' => self::WITNESS_KIND,
        ];
        if ($this->injectLeakedFields) {
            $body['proposal']['facts'] = $process['facts'] + [
                'progress_summary' => ['private_text' => 'unexpected nested fact'],
                'other_students_grades' => 1,
            ];
            $body['proposal']['secret_leak'] = 'unexpected proposal field';
            $body['nested_debug'] = ['actor_credential' => 'leaked fixture credential'];
        }

        return ['status' => 200, 'body' => $body];
    }

    public function confirmAssistedProcessAction(
        StudentActorProof $proof,
        string $processId,
        string $operationId,
        array $payload,
        string $bodyDigest,
    ): array {
        $this->confirmCalls++;
        $this->lastActionPayload = $payload['action_payload'];
        $actor = $this->actors[$proof->credential] ?? null;
        if ($actor === null) {
            return ['status' => 401, 'body' => ['state' => 'expired']];
        }
        if (! $actor['consent']) {
            return ['status' => 403, 'body' => ['state' => 'consent_revoked', 'reason' => 'personal_data_consent_required']];
        }
        if ($actor['school_id'] !== $payload['school_id'] || $actor['audience'] !== $payload['audience']) {
            return ['status' => 403, 'body' => ['state' => 'denied', 'reason' => 'audience_or_school_mismatch']];
        }
        if ($payload['audience'] === 'parent') {
            $studentId = $payload['student_id'] ?? null;
            if (! is_string($studentId) || ! in_array($studentId, $actor['student_ids'], true)) {
                return ['status' => 403, 'body' => ['state' => 'denied', 'reason' => 'guardian_student_visibility_denied']];
            }
        }
        if (! $actor['confirmable'] || $actor['hold_active']) {
            return ['status' => 409, 'body' => ['state' => 'nonconfirmable_preview', 'reason' => 'diagnostic_preview_or_hold_active']];
        }

        $process = $this->processes[$processId] ?? null;
        if ($process === null || $process['school_id'] !== $payload['school_id']) {
            return ['status' => 403, 'body' => ['state' => 'denied', 'reason' => 'process_not_found_or_foreign']];
        }
        if ($process['fact_revision'] !== $payload['fact_revision']) {
            return ['status' => 409, 'body' => ['state' => 'stale_fact_revision', 'reason' => 'fact_revision_mismatch']];
        }

        if (isset($this->operations[$operationId])) {
            $existing = $this->operations[$operationId];
            if ($existing['digest'] !== $bodyDigest) {
                return ['status' => 409, 'body' => ['state' => 'conflict', 'reason' => 'operation_digest_mismatch']];
            }
            $replayed = $existing['body'];
            $replayed['replayed'] = true;

            return ['status' => $existing['status'], 'body' => $replayed];
        }

        $body = [
            'state' => 'action_confirmed',
            'process_id' => $processId,
            'operation_id' => $operationId,
            'action_id' => $payload['action_id'],
            'process_kind' => $payload['process_kind'],
            'audience' => $payload['audience'],
            'fact_revision' => $payload['fact_revision'],
            'owner_effect_ref' => "effect:{$payload['process_kind']}:{$processId}:{$payload['action_id']}",
            'official_grade_inferred' => false,
            'replayed' => false,
            'witness' => self::WITNESS_KIND,
        ];

        $this->operations[$operationId] = [
            'status' => 200,
            'body' => $body,
            'digest' => $bodyDigest,
        ];

        return ['status' => 200, 'body' => $body];
    }

    public function reconcileAssistedProcessAction(
        StudentActorProof $proof,
        string $processId,
        string $operationId,
    ): array {
        $actor = $this->actors[$proof->credential] ?? null;
        if ($actor === null) {
            return ['status' => 401, 'body' => ['state' => 'expired']];
        }
        $op = $this->operations[$operationId] ?? null;
        if ($op === null || ($op['body']['process_id'] ?? null) !== $processId) {
            return ['status' => 404, 'body' => ['state' => 'not_found', 'reason' => 'operation_not_found']];
        }

        return ['status' => $op['status'], 'body' => $op['body']];
    }
}
