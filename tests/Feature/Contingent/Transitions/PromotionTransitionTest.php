<?php

declare(strict_types=1);

use Contingent\Contracts\PromotionProcess;
use Contingent\Domain\Models\SchoolEnrollment;
use Contingent\Domain\Models\StudentEnrollment;
use Journal\Domain\Models\AcademicDebt;
use Journal\Domain\Models\GiaAdmission;
use Platform\Contracts\TenantContext;
use SchoolOrg\Domain\Models\AcademicYear;
use SchoolOrg\Domain\Models\ClassSubject;
use SchoolOrg\Domain\Models\Discipline;
use SchoolOrg\Domain\Models\SchoolClass;

require_once __DIR__.'/../../../../Modules/Contingent/tests/Feature/Enrollment/bootstrap.php';

it('promotes by close and open without changing the school episode', function (): void {
    $fixture = enrollmentFixture();
    $active = activateEnrollmentFixture($fixture, enrolledAt: '2026-09-01');
    [$nextYear, $nextClass] = app(TenantContext::class)->runForSchool(schoolId: $fixture['school']->id, operation: function () use ($fixture): array {
        $year = AcademicYear::factory()->create(['school_id' => $fixture['school']->id, 'name' => '2027/2028', 'starts_on' => '2027-09-01', 'ends_on' => '2028-05-31']);

        return [$year, SchoolClass::factory()->create(['school_id' => $fixture['school']->id, 'academic_year_id' => $year->id, 'grade' => 8])];
    });

    app(TenantContext::class)->runForSchool(schoolId: $fixture['school']->id, operation: function () use ($fixture, $active, $nextClass): void {
        $before = SchoolEnrollment::query()->findOrFail($active->enrollmentId)->getAttributes();
        $result = app(PromotionProcess::class)->fire(edge: 'promotion.promote', classEnrollmentId: $active->classEnrollmentId, payload: ['transitioned_at' => '2027-06-01', 'next_class_id' => $nextClass->id], actorId: $fixture['actor']->id);
        $next = StudentEnrollment::query()->where('student_id', $fixture['student']->id)->where('is_active', true)->firstOrFail();

        expect($result)->toBe('promoted')
            ->and(StudentEnrollment::query()->findOrFail($active->classEnrollmentId)->left_reason->value)->toBe('year_end')
            ->and($next->class_id)->toBe($nextClass->id)
            ->and(SchoolEnrollment::query()->findOrFail($active->enrollmentId)->getAttributes())->toEqual($before);
    });
});

it('rejects graduation below the derived school maximum', function (): void {
    $fixture = enrollmentFixture();
    $active = activateEnrollmentFixture($fixture, enrolledAt: '2026-09-01');
    app(TenantContext::class)->runForSchool(schoolId: $fixture['school']->id, operation: fn () => SchoolClass::factory()->create(['school_id' => $fixture['school']->id, 'academic_year_id' => $fixture['class']->academic_year_id, 'grade' => 8]));

    app(TenantContext::class)->runForSchool(schoolId: $fixture['school']->id, operation: fn () => expect(fn () => app(PromotionProcess::class)->fire(edge: 'promotion.graduate', classEnrollmentId: $active->classEnrollmentId, payload: ['transitioned_at' => '2027-06-01'], actorId: $fixture['actor']->id))->toThrow(LogicException::class));
});

it('graduates only the maximum class with an admitted GIA record', function (): void {
    $fixture = enrollmentFixture();
    app(TenantContext::class)->runForSchool(schoolId: $fixture['school']->id, operation: fn () => $fixture['class']->update(['grade' => 9]));
    $active = activateEnrollmentFixture($fixture, enrolledAt: '2026-09-01');
    app(TenantContext::class)->runForSchool(schoolId: $fixture['school']->id, operation: fn () => GiaAdmission::factory()->admitted()->create(['school_id' => $fixture['school']->id, 'student_id' => $fixture['student']->id, 'academic_year_id' => $fixture['class']->academic_year_id, 'level' => 'basic_general']));

    app(TenantContext::class)->runForSchool(schoolId: $fixture['school']->id, operation: function () use ($fixture, $active): void {
        expect(app(PromotionProcess::class)->fire(edge: 'promotion.graduate', classEnrollmentId: $active->classEnrollmentId, payload: ['transitioned_at' => '2027-06-01'], actorId: $fixture['actor']->id))->toBe('graduated')
            ->and(SchoolEnrollment::query()->findOrFail($active->enrollmentId)->exit_basis->value)->toBe('graduation')
            ->and(StudentEnrollment::query()->findOrFail($active->classEnrollmentId)->is_active)->toBeFalse();
    });
});

it('requires a conditional promotion while a current-year debt remains open', function (): void {
    $fixture = enrollmentFixture();
    $active = activateEnrollmentFixture($fixture, enrolledAt: '2026-09-01');
    [$nextClass, $debt] = app(TenantContext::class)->runForSchool(schoolId: $fixture['school']->id, operation: function () use ($fixture): array {
        $nextYear = AcademicYear::factory()->create(['school_id' => $fixture['school']->id, 'name' => '2027/2028', 'starts_on' => '2027-09-01', 'ends_on' => '2028-05-31']);
        $nextClass = SchoolClass::factory()->create(['school_id' => $fixture['school']->id, 'academic_year_id' => $nextYear->id, 'grade' => 8]);
        $discipline = Discipline::factory()->create();
        $subject = ClassSubject::factory()->create(['school_id' => $fixture['school']->id, 'class_id' => $fixture['class']->id, 'group_id' => null, 'discipline_id' => $discipline->id]);
        $debt = AcademicDebt::factory()->create(['school_id' => $fixture['school']->id, 'student_id' => $fixture['student']->id, 'class_subject_id' => $subject->id, 'academic_year_id' => $fixture['class']->academic_year_id, 'created_by' => $fixture['actor']->id]);

        return [$nextClass, $debt];
    });

    app(TenantContext::class)->runForSchool(schoolId: $fixture['school']->id, operation: function () use ($fixture, $active, $nextClass, $debt): void {
        $process = app(PromotionProcess::class);
        expect(fn () => $process->fire(edge: 'promotion.promote', classEnrollmentId: $active->classEnrollmentId, payload: ['transitioned_at' => '2027-06-01', 'next_class_id' => $nextClass->id], actorId: $fixture['actor']->id))->toThrow(LogicException::class);
        expect($process->fire(edge: 'promotion.promote_conditionally', classEnrollmentId: $active->classEnrollmentId, payload: ['transitioned_at' => '2027-06-01', 'next_class_id' => $nextClass->id], actorId: $fixture['actor']->id))->toBe('promoted_conditionally');
        $conditional = StudentEnrollment::query()->where('student_id', $fixture['student']->id)->where('is_active', true)->firstOrFail();
        $debt->update(['status' => 'liquidated', 'resolved_on' => '2027-06-05']);

        expect($conditional->conditional_promotion)->toBeTrue()
            ->and($process->fire(edge: 'promotion.clear_debt', classEnrollmentId: $conditional->id, payload: [], actorId: $fixture['actor']->id))->toBe('promoted');
    });
});
