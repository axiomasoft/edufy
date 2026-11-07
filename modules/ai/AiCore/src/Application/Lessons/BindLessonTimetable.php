<?php

declare(strict_types=1);

namespace AiCore\Application\Lessons;

use AiCore\Contracts\Lessons\CompleteSolutionPolicyPort;
use AiCore\Contracts\Lessons\LessonPackProducerPort;
use AiCore\Contracts\Lessons\LessonProcessingAdmissionPort;
use AiCore\Contracts\Lessons\LessonSubjectAudiencePort;
use AiCore\Contracts\Lessons\LessonTimetableSlotPort;
use AiCore\Domain\Lessons\LearningContext;
use AiCore\Domain\Lessons\LessonIntent;
use AiCore\Domain\Lessons\LessonSourceBinding;
use AiCore\Domain\Models\WireCommand;
use AiCore\Domain\Sessions\Enums\AiSessionStatus;
use AiCore\Domain\Sessions\Models\AiSession;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use LogicException;

/**
 * Coordinates scheduled Lesson Timetable & Lesson Pack bindings (I09 SB1, SB2, SB3, SB5, SB6).
 * Enforces valid_to boundary policy, schedule revision fence, and refusal to fall back to independent study on slot drift.
 */
final readonly class BindLessonTimetable
{
    public function __construct(
        private LessonProcessingAdmissionPort $admission,
        private CompleteSolutionPolicyPort $completeSolutionPolicy,
        private LessonSubjectAudiencePort $subjectAudience,
        private LessonTimetableSlotPort $timetableSlot,
        private LessonPackProducerPort $lessonPackProducer,
    ) {}

    /**
     * Prepare a scheduled LessonSourceBinding outside SQL transactions.
     *
     * @param  array<string, mixed>  $request
     */
    public function prepareScheduled(array $request): LessonSourceBinding
    {
        if (DB::transactionLevel() !== 0) {
            throw new LogicException('Scheduled lesson binding requires owner observations outside a database transaction.');
        }

        $actorId = (string) ($request['actor_id'] ?? '');
        $learnerId = (string) ($request['learner_id'] ?? '');
        $schoolId = (string) ($request['school_id'] ?? '');
        $classSubjectId = (string) ($request['class_subject_id'] ?? '');
        $lessonDate = (string) ($request['lesson_date'] ?? '');
        $periodId = isset($request['period_id']) ? (string) $request['period_id'] : null;

        if ($actorId === '' || $learnerId === '' || $actorId !== $learnerId) {
            throw new AuthorizationException('SCHEDULED_LESSON_SELF_LEARNER_REQUIRED');
        }
        if ($schoolId === '' || $classSubjectId === '' || preg_match('/^\d{4}-\d{2}-\d{2}$/D', $lessonDate) !== 1) {
            throw new InvalidArgumentException('Scheduled lesson binding requires school_id, class_subject_id, and ISO lesson_date.');
        }

        $intent = new LessonIntent((string) ($request['goal'] ?? ''), (string) ($request['mode'] ?? ''));

        // SB5: Universal Socratic floor check before owner observations.
        $this->completeSolutionPolicy->assertModePermitted($intent->mode->value, 'scheduled', $schoolId);

        // SB6: External azguard processing/consent/deployment admission.
        $admitted = $this->admission->assertLessonBindingAdmitted($actorId, $learnerId, $schoolId, 'scheduled', 'ai.lesson_timetable.bind');
        if (! ($admitted['allowed'] ?? false)) {
            throw new AuthorizationException('SCHEDULED_LESSON_ADMISSION_DENIED:'.($admitted['reason'] ?? 'denied'));
        }

        // SB2: Observe School teaching and audience binding (including cross-class group resolution).
        $teaching = $this->subjectAudience->observeSubjectAudience(
            actorId: $actorId,
            learnerId: $learnerId,
            schoolId: $schoolId,
            classSubjectId: $classSubjectId,
            lessonDate: $lessonDate,
            expectedTeachingRevision: isset($request['expected_teaching_revision']) ? (string) $request['expected_teaching_revision'] : null,
        );
        if (($teaching['status'] ?? 'not_found') !== 'available') {
            $reason = (string) ($teaching['reason'] ?? $teaching['status'] ?? 'teaching_unavailable');
            if (($teaching['status'] ?? '') === 'denied') {
                throw new AuthorizationException('SCHEDULED_LESSON_SUBJECT_DENIED:'.$reason);
            }
            throw new DomainException('SCHEDULED_LESSON_TEACHING_CONFLICT_NO_FALLBACK:'.$reason);
        }

        // SB3: Observe Timetable slot, valid_to rule, and revision fence.
        $slot = $this->timetableSlot->observeTimetableSlot(
            actorId: $actorId,
            learnerId: $learnerId,
            schoolId: $schoolId,
            classSubjectId: $classSubjectId,
            lessonDate: $lessonDate,
            periodId: $periodId,
            expectedScheduleRevision: isset($request['expected_schedule_revision']) ? (string) $request['expected_schedule_revision'] : null,
        );

        if (($slot['held'] ?? false) === true) {
            throw new LogicException('Timetable slot observation may never claim a lesson was held.');
        }

        $slotStatus = (string) ($slot['status'] ?? 'unavailable');
        if (! in_array($slotStatus, ['planned', 'substituted'], true)) {
            $reason = (string) ($slot['reason'] ?? $slotStatus);
            if ($slotStatus === 'denied') {
                throw new AuthorizationException('SCHEDULED_LESSON_SLOT_DENIED:'.$reason);
            }
            // Refuses silent fallback to independent study when slot is cancelled, moved, complete_empty, conflict, or unavailable!
            throw new DomainException('SCHEDULED_LESSON_SLOT_INVALID_NO_FALLBACK:'.$slotStatus.':'.$reason);
        }

        $resolvedClassId = (string) ($teaching['class_id'] ?? '');
        $topicId = (string) ($request['topic_id'] ?? '');
        $entryId = (string) ($request['entry_id'] ?? '');
        $sectionIndex = (int) ($request['section_index'] ?? 0);
        $requestedRevision = (int) ($request['requested_material_revision'] ?? 1);
        if ($resolvedClassId === '' || $topicId === '' || $entryId === '' || $sectionIndex < 0 || $requestedRevision < 1) {
            throw new InvalidArgumentException('Scheduled lesson binding requires resolved class_id, topic_id, entry_id, section_index >= 0, and requested_material_revision >= 1.');
        }

        // SB1: Read Lesson Pack passage for the resolved learner class.
        $pack = $this->lessonPackProducer->readLessonPack(
            actorId: $actorId,
            learnerId: $learnerId,
            schoolId: $schoolId,
            classId: $resolvedClassId,
            topicId: $topicId,
            entryId: $entryId,
            sectionIndex: $sectionIndex,
            requestedRevision: $requestedRevision,
        );
        if (($pack['status'] ?? 'not_found') !== 'available') {
            $reason = (string) ($pack['reason'] ?? $pack['status'] ?? 'pack_unavailable');
            if (($pack['status'] ?? '') === 'denied') {
                throw new AuthorizationException('SCHEDULED_LESSON_PACK_DENIED:'.$reason);
            }
            throw new DomainException('SCHEDULED_LESSON_PACK_UNAVAILABLE_NO_FALLBACK:'.$reason);
        }
        if ((int) ($pack['material_revision'] ?? 0) !== $requestedRevision) {
            throw new DomainException('SCHEDULED_LESSON_PACK_REVISION_DRIFT');
        }

        $effectiveTeacherId = $slot['effective_teacher_id'] ?? $slot['planned_teacher_id'] ?? $teaching['teacher_id'] ?? null;

        return new LessonSourceBinding(
            branch: 'scheduled',
            intent: $intent,
            learnerId: $learnerId,
            schoolId: $schoolId,
            classId: $resolvedClassId,
            groupId: $teaching['group_id'] ?? null,
            classSubjectId: $classSubjectId,
            disciplineId: $teaching['discipline_id'] ?? null,
            teacherId: is_string($effectiveTeacherId) ? $effectiveTeacherId : null,
            timetableEntryId: isset($slot['timetable_entry_id']) ? (string) $slot['timetable_entry_id'] : null,
            periodId: isset($slot['period_id']) ? (string) $slot['period_id'] : $periodId,
            lessonDate: $lessonDate,
            assignmentId: null,
            topicId: $topicId,
            entryId: $entryId,
            sectionIndex: $sectionIndex,
            materialRevision: (int) $pack['material_revision'],
            teachingRevision: (string) $teaching['teaching_revision'],
            scheduleRevision: (string) $slot['schedule_revision'],
            assignmentRevision: null,
            admissionRevision: (int) ($admitted['admission_revision'] ?? 1),
            materialPassage: $pack,
            observedAt: [
                'teaching' => (string) $teaching['observed_at'],
                'schedule' => (string) $slot['observed_at'],
                'content' => (string) $pack['observed_at'],
            ],
        );
    }

    /**
     * Revalidate an existing scheduled LessonSourceBinding against current owner revisions (B10).
     * Advancing observed_at alone with identical owner revisions succeeds without drift!
     *
     * @return array{valid: bool, drift_reasons: list<string>, current_schedule_status: string, current_teacher_id: ?string}
     */
    public function revalidateScheduledBinding(string $actorId, LessonSourceBinding $binding): array
    {
        if (DB::transactionLevel() !== 0) {
            throw new LogicException('Scheduled binding revalidation must run outside a database transaction.');
        }
        if ($binding->branch !== 'scheduled' || $binding->schoolId === null || $binding->classSubjectId === null || $binding->lessonDate === null) {
            throw new InvalidArgumentException('Only a scheduled LessonSourceBinding can be revalidated against Timetable.');
        }

        $drift = [];

        $admitted = $this->admission->assertLessonBindingAdmitted($actorId, $binding->learnerId, $binding->schoolId, 'scheduled', 'ai.lesson_timetable.revalidate');
        if (! ($admitted['allowed'] ?? false)) {
            $drift[] = 'admission_revoked:'.($admitted['reason'] ?? 'denied');
        }

        $teaching = $this->subjectAudience->observeSubjectAudience(
            actorId: $actorId,
            learnerId: $binding->learnerId,
            schoolId: $binding->schoolId,
            classSubjectId: $binding->classSubjectId,
            lessonDate: $binding->lessonDate,
            expectedTeachingRevision: $binding->teachingRevision,
        );
        if (($teaching['status'] ?? '') !== 'available') {
            $drift[] = 'teaching_drift:'.($teaching['reason'] ?? $teaching['status'] ?? 'unavailable');
        }

        $slot = $this->timetableSlot->observeTimetableSlot(
            actorId: $actorId,
            learnerId: $binding->learnerId,
            schoolId: $binding->schoolId,
            classSubjectId: $binding->classSubjectId,
            lessonDate: $binding->lessonDate,
            periodId: $binding->periodId,
            expectedScheduleRevision: $binding->scheduleRevision,
        );
        $slotStatus = (string) ($slot['status'] ?? 'unavailable');
        if (! in_array($slotStatus, ['planned', 'substituted'], true)) {
            $drift[] = 'schedule_drift:'.($slot['reason'] ?? $slotStatus);
        } elseif (($slot['schedule_revision'] ?? '') !== $binding->scheduleRevision) {
            $drift[] = 'schedule_revision_changed';
        }

        $pack = $this->lessonPackProducer->readLessonPack(
            actorId: $actorId,
            learnerId: $binding->learnerId,
            schoolId: $binding->schoolId,
            classId: $binding->classId,
            topicId: $binding->topicId,
            entryId: $binding->entryId,
            sectionIndex: $binding->sectionIndex,
            requestedRevision: $binding->materialRevision,
        );
        if (($pack['status'] ?? '') !== 'available' || (int) ($pack['material_revision'] ?? 0) !== $binding->materialRevision) {
            $drift[] = 'material_drift:'.($pack['reason'] ?? 'revision_changed');
        }

        return [
            'valid' => $drift === [],
            'drift_reasons' => $drift,
            'current_schedule_status' => $slotStatus,
            'current_teacher_id' => $slot['effective_teacher_id'] ?? $slot['planned_teacher_id'] ?? null,
        ];
    }

    /**
     * Persist an idempotent scheduled timetable binding onto an active AiSession on PG16.
     *
     * @param  array<string, mixed>  $request
     * @return array{replayed: bool, session_id: string, learning_context_revision: int, binding: array<string, mixed>}
     */
    public function bindToSession(string $sessionId, string $operationId, int $expectedSessionRevision, array $request): array
    {
        if (DB::transactionLevel() !== 0) {
            throw new LogicException('Scheduled bindToSession requires owner observations outside an open SQL transaction.');
        }

        $canonicalInput = $request;
        ksort($canonicalInput);
        $requestHash = hash('sha256', (string) json_encode([
            'session_id' => $sessionId,
            'expected_session_revision' => $expectedSessionRevision,
            'request' => $canonicalInput,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

        $existingCommand = WireCommand::findOutcome('ai.lesson_timetable', $operationId);

        if ($existingCommand !== null) {
            if (! hash_equals((string) $existingCommand->input_hash, $requestHash)) {
                throw new LogicException('IDEMPOTENCY_CONFLICT');
            }
            /** @var array<string, mixed> $saved */
            $saved = json_decode((string) $existingCommand->response_body, true, 512, JSON_THROW_ON_ERROR);
            $saved['replayed'] = true;

            return $saved;
        }

        $binding = $this->prepareScheduled($request);
        $context = new LearningContext(
            intent: $binding->intent,
            checkpoint: isset($request['checkpoint']) ? (string) $request['checkpoint'] : null,
            nextStep: isset($request['next_step']) ? (string) $request['next_step'] : null,
        );

        return DB::transaction(function () use ($sessionId, $operationId, $expectedSessionRevision, $requestHash, $binding, $context): array {
            $cmd = WireCommand::findOutcome('ai.lesson_timetable', $operationId, true);

            if ($cmd !== null) {
                if (! hash_equals((string) $cmd->input_hash, $requestHash)) {
                    throw new LogicException('IDEMPOTENCY_CONFLICT');
                }
                /** @var array<string, mixed> $saved */
                $saved = json_decode((string) $cmd->response_body, true, 512, JSON_THROW_ON_ERROR);
                $saved['replayed'] = true;

                return $saved;
            }

            $session = AiSession::query()->whereKey($sessionId)->lockForUpdate()->firstOrFail();
            if ($session->status !== AiSessionStatus::Active || $session->closure_operation_id !== null) {
                throw new LogicException('Scheduled lesson binding requires an active session.');
            }
            if ($session->student_id !== $binding->learnerId || $session->school_id !== $binding->schoolId) {
                throw new AuthorizationException('SCHEDULED_LESSON_SESSION_SCOPE_MISMATCH');
            }
            if ($session->learning_context_revision !== $expectedSessionRevision) {
                throw new LogicException('SESSION_LEARNING_CONTEXT_REVISION_CONFLICT');
            }

            $nextRevision = $expectedSessionRevision + 1;
            if ($session->learning_context === null) {
                $session->forceFill([
                    'class_id' => $binding->classId,
                    'discipline_id' => $binding->disciplineId ?? $session->discipline_id,
                    'kb_topic_id' => $binding->topicId,
                    'cnt_module_id' => $binding->entryId,
                ])->save();
            }
            $session->forceFill([
                'learning_context' => $context->toArray(),
                'learning_context_revision' => $nextRevision,
            ])->save();

            $response = [
                'replayed' => false,
                'session_id' => (string) $session->id,
                'learning_context_revision' => $nextRevision,
                'binding' => $binding->toArray(),
            ];

            WireCommand::recordOutcome(
                callerService: 'ai.lesson_timetable',
                operationId: $operationId,
                inputHash: $requestHash,
                authorizationBinding: 'lesson_timetable:'.$binding->schoolId.':'.$binding->learnerId,
                responseBody: $response,
            );

            return $response;
        });
    }
}
