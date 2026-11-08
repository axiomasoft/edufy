<?php

declare(strict_types=1);

use Edufy\Runtime\CapabilityUnavailable;
use Timetable\Contracts\LessonScheduleSlotObservation;
use Timetable\Infrastructure\Unavailable\Domain\UnavailableLessonSchedulePolicy;

it('fails closed in UnavailableLessonSchedulePolicy with school.timetable.lesson_schedule_policy_unavailable', function (): void {
    $adapter = new UnavailableLessonSchedulePolicy;

    try {
        $adapter->resolveSchedulePolicy('u1', 'u1', 'sch-1', 'cs-1', '2026-10-15', 'p-1');
        $this->fail('Expected CapabilityUnavailable.');
    } catch (CapabilityUnavailable $e) {
        expect($e->getMessage())->toContain('school.timetable.lesson_schedule_policy');
    }
});

it('never claims a lesson was held in LessonScheduleSlotObservation (held === false)', function (): void {
    $obs = new LessonScheduleSlotObservation(
        status: 'planned',
        schoolId: 'sch-1',
        classSubjectId: 'cs-1',
        lessonDate: '2026-10-15',
        periodId: 'p-1',
        timetableEntryId: 'te-1',
        plannedTeacherId: 't-1',
        effectiveTeacherId: 't-1',
        startsAt: '09:00',
        endsAt: '09:45',
        validToRule: 'exclusive',
        scheduleRevision: 'rev-1',
        observedAt: '2026-10-15T08:00:00.000000Z',
    );

    expect($obs->held)->toBeFalse()
        ->and($obs->validToRule)->toBe('exclusive');
});
