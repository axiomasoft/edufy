<?php

declare(strict_types=1);

use AiCore\Application\Lessons\BindLessonTimetable;
use AiCore\Contracts\Lessons\CompleteSolutionPolicyPort;
use AiCore\Contracts\Lessons\LessonPackProducerPort;
use AiCore\Contracts\Lessons\LessonProcessingAdmissionPort;
use AiCore\Contracts\Lessons\LessonSubjectAudiencePort;
use AiCore\Contracts\Lessons\LessonTimetableSlotPort;
use AiCore\Domain\Sessions\Enums\AiSessionStatus;
use AiCore\Domain\Sessions\Models\AiSession;
use AiCore\Tests\Support\SyntheticP04DomainWitnesses;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Testing\CommittedDatabase;
use Edufy\Testing\ServiceTestCase;
use Illuminate\Support\Str;

uses(ServiceTestCase::class, CommittedDatabase::class);

it('binds fail-closed Unavailable timetable slot adapter by default in AiCoreServiceProvider', function (): void {
    $learnerId = (string) Str::uuid7();

    expect(fn () => app(BindLessonTimetable::class)->prepareScheduled([
        'actor_id' => $learnerId,
        'learner_id' => $learnerId,
        'school_id' => (string) Str::uuid7(),
        'class_subject_id' => (string) Str::uuid7(),
        'lesson_date' => '2026-10-15',
        'topic_id' => 'topic-1',
        'entry_id' => 'entry-1',
        'goal' => 'Подготовка к уроку',
        'mode' => 'guide',
    ]))->toThrow(CapabilityUnavailable::class);
});

it('persists scheduled timetable lesson binding onto AiSession on PG16 and enforces revision conflicts', function (): void {
    $witness = new SyntheticP04DomainWitnesses;
    app()->instance(LessonProcessingAdmissionPort::class, $witness);
    app()->instance(CompleteSolutionPolicyPort::class, $witness);
    app()->instance(LessonSubjectAudiencePort::class, $witness);
    app()->instance(LessonTimetableSlotPort::class, $witness);
    app()->instance(LessonPackProducerPort::class, $witness);

    $schoolId = (string) Str::uuid7();
    $learnerId = (string) Str::uuid7();
    $classId = (string) Str::uuid7();
    $classSubjectId = (string) Str::uuid7();
    $disciplineId = (string) Str::uuid7();
    $topicId = (string) Str::uuid7();
    $entryId = (string) Str::uuid7();
    $lessonDate = '2026-10-15';

    $witness->subjectAudiences["{$schoolId}|{$classSubjectId}"] = [
        'status' => 'available',
        'reason' => null,
        'school_id' => $schoolId,
        'learner_id' => $learnerId,
        'class_subject_id' => $classSubjectId,
        'discipline_id' => $disciplineId,
        'class_id' => $classId,
        'group_id' => null,
        'teacher_id' => 'teacher-1',
        'ai_enabled' => true,
        'teaching_revision' => 'teach-rev-1',
        'observed_at' => '2026-10-15T08:00:00.000000Z',
    ];
    $witness->timetableSlots["{$schoolId}|{$classSubjectId}|{$lessonDate}"] = [
        'status' => 'planned',
        'reason' => null,
        'school_id' => $schoolId,
        'class_subject_id' => $classSubjectId,
        'lesson_date' => $lessonDate,
        'period_id' => 'period-1',
        'timetable_entry_id' => 'tt-entry-1',
        'planned_teacher_id' => 'teacher-1',
        'effective_teacher_id' => 'teacher-1',
        'starts_at' => '08:30',
        'ends_at' => '09:15',
        'valid_to_rule' => 'exclusive',
        'schedule_revision' => 'sched-rev-1',
        'observed_at' => '2026-10-15T08:00:00.000000Z',
        'moved_to_date' => null,
        'moved_to_period_id' => null,
        'held' => false,
    ];

    app(TenantContext::class)->runFor(new TenantKey('school', $schoolId), function () use ($schoolId, $learnerId, $classSubjectId, $lessonDate, $topicId, $entryId): void {
        $session = AiSession::query()->create([
            'student_id' => $learnerId,
            'school_id' => $schoolId,
            'initiated_by' => $learnerId,
            'status' => AiSessionStatus::Active,
            'learning_context_revision' => 0,
            'tasks_total' => 0,
            'tasks_completed' => 0,
            'hint_requests' => 0,
            'self_corrections' => 0,
            'closure_attempts' => 0,
        ]);

        $opId = (string) Str::uuid7();
        $request = [
            'actor_id' => $learnerId,
            'learner_id' => $learnerId,
            'school_id' => $schoolId,
            'class_subject_id' => $classSubjectId,
            'lesson_date' => $lessonDate,
            'topic_id' => $topicId,
            'entry_id' => $entryId,
            'section_index' => 0,
            'requested_material_revision' => 1,
            'goal' => 'Подготовиться к плановому уроку',
            'mode' => 'explain',
        ];

        $bound = app(BindLessonTimetable::class)->bindToSession($session->id, $opId, 0, $request);
        expect($bound['learning_context_revision'])->toBe(1)
            ->and($bound['binding']['schedule_revision'])->toBe('sched-rev-1')
            ->and($bound['binding']['held'])->toBeFalse();

        // Stale expected_session_revision fails with SESSION_LEARNING_CONTEXT_REVISION_CONFLICT.
        expect(fn () => app(BindLessonTimetable::class)->bindToSession($session->id, (string) Str::uuid7(), 0, $request))
            ->toThrow(LogicException::class, 'SESSION_LEARNING_CONTEXT_REVISION_CONFLICT');
    });
});
