<?php

declare(strict_types=1);

namespace Tests\Fixtures;

use App\Workspace\StudentActorProof;
use App\Workspace\StudentTextJourneyRelayPort;

require_once dirname(__DIR__, 2).'/src/Workspace/Core/bootstrap.php';

/**
 * SYNTHETIC test witness for Student BFF text learning journey and runtime continuation (P09 / I32, I33).
 */
final class SyntheticStudentTextJourneyRelay implements StudentTextJourneyRelayPort
{
    public const string WITNESS_KIND = 'SYNTHETIC_STUDENT_TEXT_JOURNEY_P09_WITNESS';

    /** @var array<string, array{learner_id: string, school_id: string, consent: bool}> */
    public array $actors = [];

    /** @var array<string, array<string, mixed>> */
    public array $sessions = [];

    /** @var array<string, list<array<string, mixed>>> */
    public array $turns = [];

    /** @var array<string, array{status: int, body: array<string, mixed>, digest: string}> */
    public array $operations = [];

    public string $aiAvailability = 'available';

    public function authorizeActor(string $credential, string $learnerId, string $schoolId, bool $consent = true): void
    {
        $this->actors[$credential] = [
            'learner_id' => $learnerId,
            'school_id' => $schoolId,
            'consent' => $consent,
        ];
    }

    public function seedSession(
        string $sessionId,
        string $learnerId,
        string $schoolId,
        string $selectionRevision = 'sel-rev-1',
        string $profileDigest = 'prof-digest-v1',
        string $materialDigest = 'mat-digest-v1',
        bool $closed = false,
    ): void {
        $this->sessions[$sessionId] = [
            'session_id' => $sessionId,
            'learner_id' => $learnerId,
            'school_id' => $schoolId,
            'selection_revision' => $selectionRevision,
            'profile_digest' => $profileDigest,
            'material_digest' => $materialDigest,
            'closed' => $closed,
        ];
        $this->turns[$sessionId] ??= [];
    }

    public function submitTurn(
        StudentActorProof $proof,
        string $sessionId,
        string $operationId,
        array $payload,
        string $bodyDigest,
    ): array {
        $actor = $this->actors[$proof->credential] ?? null;
        if ($actor === null) {
            return ['status' => 401, 'body' => ['state' => 'expired']];
        }
        if (! $actor['consent']) {
            return ['status' => 403, 'body' => ['state' => 'consent_revoked', 'reason' => 'personal_data_consent_required']];
        }

        $session = $this->sessions[$sessionId] ?? null;
        if ($session === null || $session['learner_id'] !== $actor['learner_id'] || $session['school_id'] !== $payload['school_id']) {
            return ['status' => 403, 'body' => ['state' => 'denied', 'reason' => 'foreign_or_missing_session']];
        }
        if ($session['closed']) {
            return ['status' => 409, 'body' => ['state' => 'session_closed', 'reason' => 'session_already_closed', 'writable' => false]];
        }

        if (isset($this->operations[$operationId])) {
            $existing = $this->operations[$operationId];
            if ($existing['digest'] !== $bodyDigest) {
                return ['status' => 409, 'body' => ['state' => 'conflict', 'reason' => 'operation_digest_mismatch']];
            }
            $replayedBody = $existing['body'];
            $replayedBody['replayed'] = true;

            return ['status' => $existing['status'], 'body' => $replayedBody];
        }

        $currentCount = count($this->turns[$sessionId] ?? []);
        if ($payload['turn_sequence'] !== $currentCount + 1) {
            return ['status' => 409, 'body' => ['state' => 'conflict', 'reason' => 'turn_sequence_conflict']];
        }

        $msgRef = 'msg-turn-'.$payload['turn_sequence'];
        $replyRef = 'reply-turn-'.$payload['turn_sequence'];
        $replyText = 'Ответ тьютора по теме (шаг '.$payload['turn_sequence'].'): '.$payload['message_text'];

        $turnEntry = [
            'turn_sequence' => $payload['turn_sequence'],
            'operation_id' => $operationId,
            'message_ref' => $msgRef,
            'student_message' => $payload['message_text'],
            'reply_message_ref' => $replyRef,
            'reply_text' => $replyText,
            'deployment_id' => 'dep-ru-primary-v1',
        ];
        $this->turns[$sessionId][] = $turnEntry;

        $response = [
            'status' => 200,
            'body' => [
                'state' => 'turn_completed',
                'session_id' => $sessionId,
                'operation_id' => $operationId,
                'turn_sequence' => $payload['turn_sequence'],
                'message_ref' => $msgRef,
                'reply_message_ref' => $replyRef,
                'reply_text' => $replyText,
                'deployment_id' => 'dep-ru-primary-v1',
                'replayed' => false,
                'witness' => self::WITNESS_KIND,
            ],
        ];
        $this->operations[$operationId] = [
            'status' => 200,
            'body' => $response['body'],
            'digest' => $bodyDigest,
        ];

        return $response;
    }

    public function readTurnHistory(
        StudentActorProof $proof,
        string $sessionId,
        ?int $afterTurn = null,
        ?string $selectionRevision = null,
    ): array {
        $actor = $this->actors[$proof->credential] ?? null;
        if ($actor === null) {
            return ['status' => 401, 'body' => ['state' => 'expired']];
        }
        if (! $actor['consent']) {
            return ['status' => 403, 'body' => ['state' => 'consent_revoked', 'reason' => 'personal_data_consent_required']];
        }

        $session = $this->sessions[$sessionId] ?? null;
        if ($session === null || $session['learner_id'] !== $actor['learner_id']) {
            return ['status' => 403, 'body' => ['state' => 'denied', 'reason' => 'foreign_or_missing_session']];
        }

        $turns = $this->turns[$sessionId] ?? [];
        if ($afterTurn !== null) {
            $turns = array_values(array_filter(
                $turns,
                static fn (array $t): bool => (int) ($t['turn_sequence'] ?? 0) > $afterTurn,
            ));
        }

        return [
            'status' => 200,
            'body' => [
                'state' => 'ready',
                'session_id' => $sessionId,
                'selection_revision' => $selectionRevision ?? $session['selection_revision'],
                'turn_count' => count($turns),
                'turns' => $turns,
                'ai_availability' => $this->aiAvailability,
                'witness' => self::WITNESS_KIND,
            ],
        ];
    }

    public function readTurnStatus(
        StudentActorProof $proof,
        string $sessionId,
        string $operationId,
    ): array {
        $actor = $this->actors[$proof->credential] ?? null;
        if ($actor === null) {
            return ['status' => 401, 'body' => ['state' => 'expired']];
        }
        $session = $this->sessions[$sessionId] ?? null;
        if ($session === null || $session['learner_id'] !== $actor['learner_id']) {
            return ['status' => 403, 'body' => ['state' => 'denied', 'reason' => 'foreign_or_missing_session']];
        }
        $op = $this->operations[$operationId] ?? null;
        if ($op === null) {
            return ['status' => 404, 'body' => ['state' => 'not_found', 'reason' => 'operation_not_found']];
        }

        return ['status' => $op['status'], 'body' => $op['body']];
    }

    public function continueRuntimeSession(
        StudentActorProof $proof,
        string $sessionId,
        string $operationId,
        string $selectionRevision,
        int $expectedTurnSequence,
    ): array {
        $actor = $this->actors[$proof->credential] ?? null;
        if ($actor === null) {
            return ['status' => 401, 'body' => ['state' => 'expired']];
        }
        if (! $actor['consent']) {
            return ['status' => 403, 'body' => ['state' => 'consent_revoked', 'reason' => 'personal_data_consent_required']];
        }
        $session = $this->sessions[$sessionId] ?? null;
        if ($session === null || $session['learner_id'] !== $actor['learner_id']) {
            return ['status' => 403, 'body' => ['state' => 'denied', 'reason' => 'foreign_or_missing_session']];
        }
        if ($session['closed']) {
            return ['status' => 409, 'body' => ['state' => 'session_closed', 'reason' => 'cannot_continue_closed_session_in_place', 'writable' => false]];
        }

        $currentCount = count($this->turns[$sessionId] ?? []);
        if ($expectedTurnSequence !== $currentCount) {
            return [
                'status' => 409,
                'body' => [
                    'state' => 'stale_turn_watermark',
                    'reason' => 'expected_turn_sequence_mismatch',
                    'current_turn_sequence' => $currentCount,
                ],
            ];
        }

        return [
            'status' => 200,
            'body' => [
                'state' => 'runtime_continued',
                'session_id' => $sessionId,
                'operation_id' => $operationId,
                'resumed_at_turn' => $currentCount,
                'selection_revision' => $selectionRevision,
                'profile_digest' => $session['profile_digest'],
                'material_digest' => $session['material_digest'],
                'writable' => true,
                'witness' => self::WITNESS_KIND,
            ],
        ];
    }
}
