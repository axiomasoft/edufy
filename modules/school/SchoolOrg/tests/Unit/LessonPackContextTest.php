<?php

declare(strict_types=1);

use Edufy\Runtime\CapabilityUnavailable;
use SchoolOrg\Contracts\LessonTeachingBindingObservation;
use SchoolOrg\Infrastructure\Unavailable\Domain\UnavailableLessonPackSubjectAuthority;

it('fails closed in UnavailableLessonPackSubjectAuthority with school.lesson_pack.subject_authority_unavailable', function (): void {
    $adapter = new UnavailableLessonPackSubjectAuthority;

    try {
        $adapter->authorizeSubjectAudience('u1', 'u1', 'sch-1', 'cs-1', 'cls-1', null, '2026-10-15');
        $this->fail('Expected CapabilityUnavailable.');
    } catch (CapabilityUnavailable $e) {
        expect($e->getMessage())->toContain('school.lesson_pack.subject_audience');
    }
});

it('captures teachingRevision and aiEnabled state on LessonTeachingBindingObservation', function (): void {
    $obs = new LessonTeachingBindingObservation(
        status: 'available',
        schoolId: 'sch-1',
        learnerId: 'u1',
        classSubjectId: 'cs-1',
        disciplineId: 'disc-1',
        classId: 'cls-1',
        groupId: null,
        teacherId: 't-1',
        aiEnabled: true,
        teachingRevision: 'rev-1',
        observedAt: '2026-10-15T08:00:00.000000Z',
    );

    expect($obs->status)->toBe('available')
        ->and($obs->aiEnabled)->toBeTrue()
        ->and($obs->teachingRevision)->toBe('rev-1');
});
