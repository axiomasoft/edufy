<?php

declare(strict_types=1);

use AiCore\Application\Lessons\BindLessonTimetable;
use AiCore\Infrastructure\Unavailable\Domain\UnavailableLessonTimetableSlot;
use AiCore\Tests\Support\SyntheticP04DomainWitnesses;
use Edufy\Runtime\CapabilityUnavailable;

it('fails closed on default UnavailableLessonTimetableSlot adapter', function (): void {
    expect(fn () => (new UnavailableLessonTimetableSlot)->observeTimetableSlot('u1', 'u1', 's1', 'cs1', '2026-10-15'))
        ->toThrow(CapabilityUnavailable::class);
});

it('binds scheduled lessons with effective substituted teacher, never claims held, and detects slot move/cancel drift without fallback', function (): void {
    $witness = new SyntheticP04DomainWitnesses;
    $service = new BindLessonTimetable($witness, $witness, $witness, $witness, $witness);

    $learnerId = '0195f000-0000-7000-8000-000000000001';
    $schoolId = '0195f000-0000-7000-8000-000000000010';
    $classId = '0195f000-0000-7000-8000-000000000020';
    $classSubjectId = '0195f000-0000-7000-8000-000000000030';
    $lessonDate = '2026-10-15';

    $witness->subjectAudiences["{$schoolId}|{$classSubjectId}"] = [
        'status' => 'available',
        'reason' => null,
        'school_id' => $schoolId,
        'learner_id' => $learnerId,
        'class_subject_id' => $classSubjectId,
        'discipline_id' => 'disc-math',
        'class_id' => $classId,
        'group_id' => null,
        'teacher_id' => 'teacher-planned',
        'ai_enabled' => true,
        'teaching_revision' => 'teach-rev-1',
        'observed_at' => '2026-10-15T08:00:00.000000Z',
    ];
    $witness->timetableSlots["{$schoolId}|{$classSubjectId}|{$lessonDate}"] = [
        'status' => 'substituted',
        'reason' => null,
        'school_id' => $schoolId,
        'class_subject_id' => $classSubjectId,
        'lesson_date' => $lessonDate,
        'period_id' => 'period-2',
        'timetable_entry_id' => 'entry-slot-1',
        'planned_teacher_id' => 'teacher-planned',
        'effective_teacher_id' => 'teacher-substitute',
        'starts_at' => '09:00',
        'ends_at' => '09:45',
        'valid_to_rule' => 'exclusive',
        'schedule_revision' => 'sched-rev-1',
        'observed_at' => '2026-10-15T08:00:00.000000Z',
        'moved_to_date' => null,
        'moved_to_period_id' => null,
        'held' => false,
    ];

    $binding = $service->prepareScheduled([
        'actor_id' => $learnerId,
        'learner_id' => $learnerId,
        'school_id' => $schoolId,
        'class_subject_id' => $classSubjectId,
        'lesson_date' => $lessonDate,
        'topic_id' => 'topic-algebra',
        'entry_id' => 'entry-alg-1',
        'section_index' => 0,
        'requested_material_revision' => 1,
        'goal' => 'Подготовиться к уроку алгебры',
        'mode' => 'guide',
    ]);

    expect($binding->branch)->toBe('scheduled')
        ->and($binding->teacherId)->toBe('teacher-substitute')
        ->and($binding->held)->toBeFalse()
        ->and($binding->scheduleRevision)->toBe('sched-rev-1');

    // Advancing only observed_at on timetable/teaching revalidates cleanly without drift.
    $witness->timetableSlots["{$schoolId}|{$classSubjectId}|{$lessonDate}"]['observed_at'] = '2026-10-15T09:15:00.000000Z';
    $recheck = $service->revalidateScheduledBinding($learnerId, $binding);
    expect($recheck['valid'])->toBeTrue()
        ->and($recheck['drift_reasons'])->toBe([]);

    // Moving or cancelling the slot causes revalidation to report schedule_drift and refuses new scheduled preparation without fallback.
    $witness->timetableSlots["{$schoolId}|{$classSubjectId}|{$lessonDate}"]['status'] = 'cancelled';
    $witness->timetableSlots["{$schoolId}|{$classSubjectId}|{$lessonDate}"]['reason'] = 'slot_cancelled';
    $witness->timetableSlots["{$schoolId}|{$classSubjectId}|{$lessonDate}"]['schedule_revision'] = 'sched-rev-2';

    $driftCheck = $service->revalidateScheduledBinding($learnerId, $binding);
    expect($driftCheck['valid'])->toBeFalse()
        ->and($driftCheck['drift_reasons'])->toContain('schedule_drift:schedule_revision_drift');

    expect(fn () => $service->prepareScheduled([
        'actor_id' => $learnerId,
        'learner_id' => $learnerId,
        'school_id' => $schoolId,
        'class_subject_id' => $classSubjectId,
        'lesson_date' => $lessonDate,
        'topic_id' => 'topic-algebra',
        'entry_id' => 'entry-alg-1',
        'section_index' => 0,
        'requested_material_revision' => 1,
        'goal' => 'Подготовиться к уроку алгебры',
        'mode' => 'guide',
    ]))->toThrow(DomainException::class, 'SCHEDULED_LESSON_SLOT_INVALID_NO_FALLBACK:cancelled:slot_cancelled');
});
