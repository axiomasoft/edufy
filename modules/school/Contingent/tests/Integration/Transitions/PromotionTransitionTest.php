<?php

declare(strict_types=1);

use Contingent\Contracts\PromotionProcess;
use Contingent\Domain\Fsm\PromotionState;
use Contingent\Domain\Models\PromotionFact;
use Contingent\Domain\Models\SchoolEnrollment;
use Contingent\Domain\Models\StudentEnrollment;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Journal\Domain\Models\AcademicDebt;
use Journal\Domain\Models\GiaAdmission;
use Journal\Tests\Support\ScriptedAccountHistory;
use SchoolOrg\Domain\Models\AcademicYear;
use SchoolOrg\Domain\Models\ClassSubject;
use SchoolOrg\Domain\Models\Discipline;
use SchoolOrg\Domain\Models\SchoolClass;
use SchoolOrg\Tests\Support\AuditRecord as AuditLog;
use SchoolOrg\Tests\Support\EnrollmentOrderFixture;

// C1.1: the scenario sets up through the Journal module of the same school service, so this file runs in the
// whole-app integration suite (tests/Integration), not in the Contingent-only application closure.
uses(RefreshDatabase::class);

// C1.1: identity serves no canonical_account_resolver.history_ids yet (production fails closed); script the owner.
beforeEach(fn () => ScriptedAccountHistory::current());

require_once dirname(__DIR__, 6).'/modules/school/Contingent/tests/Feature/Enrollment/bootstrap.php';

it('SC-PROMOTION-001 promotes by close and open without changing the school episode', function (): void {
    $fixture = enrollmentFixture();
    $active = activateEnrollmentFixture($fixture, enrolledAt: '2026-09-01');
    [$nextYear, $nextClass] = app(TenantContext::class)->runFor(new TenantKey('school', $fixture['school']->id), function () use ($fixture): array {
        $year = AcademicYear::factory()->create(['school_id' => $fixture['school']->id, 'name' => '2027/2028', 'starts_on' => '2027-09-01', 'ends_on' => '2028-05-31']);

        return [$year, SchoolClass::factory()->create(['school_id' => $fixture['school']->id, 'academic_year_id' => $year->id, 'grade' => 8])];
    });

    app(TenantContext::class)->runFor(new TenantKey('school', $fixture['school']->id), function () use ($fixture, $active, $nextClass): void {
        $before = SchoolEnrollment::query()->findOrFail($active->enrollmentId)->getAttributes();
        $result = app(PromotionProcess::class)->fire(edge: 'promotion.promote', classEnrollmentId: $active->classEnrollmentId ?? throw new LogicException('Expected class enrollment.'), payload: EnrollmentOrderFixture::payload(['transitioned_at' => '2027-06-01', 'next_class_id' => $nextClass->id], edge: 'promotion.promote', subjectId: null), actorId: $fixture['actor']->id);
        $next = StudentEnrollment::query()->where('student_id', $fixture['student']->id)->where('is_active', true)->firstOrFail();

        expect($result)->toBe('promoted')
            ->and(StudentEnrollment::query()->findOrFail($active->classEnrollmentId)->left_reason?->value)->toBe('year_end')
            ->and($next->class_id)->toBe($nextClass->id)
            ->and(SchoolEnrollment::query()->findOrFail($active->enrollmentId)->getAttributes())->toEqual($before);
    });
});

it('rejects graduation below the derived school maximum', function (): void {
    $fixture = enrollmentFixture();
    $active = activateEnrollmentFixture($fixture, enrolledAt: '2026-09-01');
    app(TenantContext::class)->runFor(new TenantKey('school', $fixture['school']->id), fn () => SchoolClass::factory()->create(['school_id' => $fixture['school']->id, 'academic_year_id' => $fixture['class']->academic_year_id, 'grade' => 8]));

    app(TenantContext::class)->runFor(new TenantKey('school', $fixture['school']->id), fn () => expect(fn () => app(PromotionProcess::class)->fire(edge: 'promotion.graduate', classEnrollmentId: $active->classEnrollmentId ?? throw new LogicException('Expected class enrollment.'), payload: EnrollmentOrderFixture::payload(['transitioned_at' => '2027-06-01'], edge: 'promotion.graduate', subjectId: null), actorId: $fixture['actor']->id))->toThrow(LogicException::class));
});

it('graduates only the maximum class with an admitted GIA record', function (): void {
    $fixture = enrollmentFixture();
    app(TenantContext::class)->runFor(new TenantKey('school', $fixture['school']->id), fn () => $fixture['class']->update(['grade' => 9]));
    $active = activateEnrollmentFixture($fixture, enrolledAt: '2026-09-01');
    app(TenantContext::class)->runFor(new TenantKey('school', $fixture['school']->id), fn () => GiaAdmission::factory()->admitted()->create(['school_id' => $fixture['school']->id, 'student_id' => $fixture['student']->id, 'academic_year_id' => $fixture['class']->academic_year_id, 'level' => 'basic_general']));

    app(TenantContext::class)->runFor(new TenantKey('school', $fixture['school']->id), function () use ($fixture, $active): void {
        expect(app(PromotionProcess::class)->fire(edge: 'promotion.graduate', classEnrollmentId: $active->classEnrollmentId ?? throw new LogicException('Expected class enrollment.'), payload: EnrollmentOrderFixture::payload(['transitioned_at' => '2027-06-01'], edge: 'promotion.graduate', subjectId: null), actorId: $fixture['actor']->id))->toBe('graduated')
            ->and(SchoolEnrollment::query()->findOrFail($active->enrollmentId)->exit_basis?->value)->toBe('graduation')
            ->and(StudentEnrollment::query()->findOrFail($active->classEnrollmentId)->is_active)->toBeFalse();
    });
});

it('FSM-09 AC-6 denies school B staff retaining a school A enrollment and audits the attempt', function (): void {
    $a = enrollmentFixture();
    $active = activateEnrollmentFixture($a, enrolledAt: '2026-09-01');
    $b = enrollmentFixture(student: $a['student']);

    app(TenantContext::class)->runFor(new TenantKey('school', $a['school']->id), function () use ($active, $b): void {
        $classEnrollmentId = $active->classEnrollmentId ?? throw new LogicException('Expected class enrollment.');
        $classEnrollment = StudentEnrollment::query()->findOrFail($classEnrollmentId);
        $before = $classEnrollment->getAttributes();
        $state = app(PromotionState::class)->read($before);
        $auditCount = AuditLog::query()->where('action', 'promotion.retain.denied')->count();

        expect($state)->toBe('enrolled_current_year');
        expect(fn () => app(PromotionProcess::class)->fire(
            edge: 'promotion.retain',
            classEnrollmentId: $classEnrollmentId,
            payload: EnrollmentOrderFixture::payload(['transitioned_at' => '2027-06-01'], edge: 'promotion.retain', subjectId: $classEnrollmentId),
            actorId: $b['actor']->id,
        ))->toThrow(LogicException::class);

        expect(StudentEnrollment::query()->findOrFail($classEnrollmentId)->getAttributes())->toEqual($before)
            ->and(app(PromotionState::class)->read($before))->toBe('enrolled_current_year')
            ->and(PromotionFact::query()->where('from_enrollment_id', $classEnrollmentId)->count())->toBe(0)
            ->and(AuditLog::query()->where('action', 'promotion.retain.denied')->count())->toBe($auditCount + 1);
    });
});

it('SC-PROMOTION-002 requires a conditional promotion while a current-year debt remains open', function (): void {
    $fixture = enrollmentFixture();
    $active = activateEnrollmentFixture($fixture, enrolledAt: '2026-09-01');
    [$nextClass, $debt] = app(TenantContext::class)->runFor(new TenantKey('school', $fixture['school']->id), function () use ($fixture): array {
        $nextYear = AcademicYear::factory()->create(['school_id' => $fixture['school']->id, 'name' => '2027/2028', 'starts_on' => '2027-09-01', 'ends_on' => '2028-05-31']);
        $nextClass = SchoolClass::factory()->create(['school_id' => $fixture['school']->id, 'academic_year_id' => $nextYear->id, 'grade' => 8]);
        $discipline = Discipline::factory()->create();
        $subject = ClassSubject::factory()->create(['school_id' => $fixture['school']->id, 'class_id' => $fixture['class']->id, 'group_id' => null, 'discipline_id' => $discipline->id]);
        $debt = AcademicDebt::factory()->create(['school_id' => $fixture['school']->id, 'student_id' => $fixture['student']->id, 'class_subject_id' => $subject->id, 'academic_year_id' => $fixture['class']->academic_year_id, 'created_by' => $fixture['actor']->id]);

        return [$nextClass, $debt];
    });

    app(TenantContext::class)->runFor(new TenantKey('school', $fixture['school']->id), function () use ($fixture, $active, $nextClass, $debt): void {
        $process = app(PromotionProcess::class);
        expect(fn () => $process->fire(edge: 'promotion.promote', classEnrollmentId: $active->classEnrollmentId ?? throw new LogicException('Expected class enrollment.'), payload: EnrollmentOrderFixture::payload(['transitioned_at' => '2027-06-01', 'next_class_id' => $nextClass->id], edge: 'promotion.promote', subjectId: null), actorId: $fixture['actor']->id))->toThrow(LogicException::class);
        expect($process->fire(edge: 'promotion.promote_conditionally', classEnrollmentId: $active->classEnrollmentId ?? throw new LogicException('Expected class enrollment.'), payload: EnrollmentOrderFixture::payload(['transitioned_at' => '2027-06-01', 'next_class_id' => $nextClass->id], edge: 'promotion.promote_conditionally', subjectId: null), actorId: $fixture['actor']->id))->toBe('promoted_conditionally');
        $conditional = StudentEnrollment::query()->where('student_id', $fixture['student']->id)->where('is_active', true)->firstOrFail();
        $debt->update(['status' => 'liquidated', 'resolved_on' => '2027-06-05']);

        expect($conditional->conditional_promotion)->toBeTrue()
            ->and($process->fire(edge: 'promotion.clear_debt', classEnrollmentId: $conditional->id, payload: [], actorId: $fixture['actor']->id))->toBe('promoted');
    });
});
