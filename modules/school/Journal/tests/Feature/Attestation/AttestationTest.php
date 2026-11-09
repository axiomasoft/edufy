<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Contingent\Contracts\GiaAdmission as GiaAdmissionPort;
use Contingent\Domain\Models\EnrollmentLeave;
use Contingent\Domain\Models\SchoolEnrollment;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Journal\Application\Attestation\RecordDebtAttempt;
use Journal\Application\Ports\Platform\DataLifecycleRegistry;
use Journal\Contracts\JournalException;
use Journal\Domain\Models\AbsenceEpisode;
use Journal\Domain\Models\AcademicDebt;
use Journal\Domain\Models\AcademicDebtAttempt;
use Journal\Domain\Models\GiaAdmission;
use Journal\Domain\Models\GiaResult;
use Journal\Tests\Feature\Marks\JournalFixture;
use SchoolOrg\Domain\Models\AcademicYear;
use SchoolOrg\Domain\Models\ClassGroup;
use SchoolOrg\Domain\Models\ClassSubject;
use SchoolOrg\Domain\Models\Discipline;
use SchoolOrg\Domain\Models\School;
use SchoolOrg\Tests\Support\CanonicalAccount as User;
use Tests\TestCase;

it('publishes a fail-closed GIA admission predicate backed by journal rows', function (): void {
    $school = School::factory()->create();
    $student = User::factory()->create();

    app(TenantContext::class)->runFor(new TenantKey('school', $school->id), function () use ($school, $student): void {
        $year = AcademicYear::factory()->create(['school_id' => $school->id]);

        expect(app(GiaAdmissionPort::class)->isAdmitted(studentId: $student->id, academicYearId: $year->id, level: 'basic_general'))->toBeFalse();

        GiaAdmission::factory()->admitted()->create(['school_id' => $school->id, 'student_id' => $student->id, 'academic_year_id' => $year->id]);

        expect(app(GiaAdmissionPort::class)->isAdmitted(studentId: $student->id, academicYearId: $year->id, level: 'basic_general'))->toBeTrue();
    });
});

it('rejects a GIA admission without the canonical prerequisites', function (): void {
    $school = School::factory()->create();
    $student = User::factory()->create();

    app(TenantContext::class)->runFor(new TenantKey('school', $school->id), function () use ($school, $student): void {
        $year = AcademicYear::factory()->create(['school_id' => $school->id]);

        expect(fn () => GiaAdmission::factory()->create(['school_id' => $school->id, 'student_id' => $student->id, 'academic_year_id' => $year->id, 'status' => 'admitted']))->toThrow(QueryException::class);
    });
});

it('registers all attestation carriers in the data lifecycle registry', function (): void {
    $lifecycle = app(DataLifecycleRegistry::class);

    expect($lifecycle->erasureFor(AcademicDebt::class))->not->toBeNull()
        ->and($lifecycle->erasureFor(AcademicDebtAttempt::class))->not->toBeNull()
        ->and($lifecycle->erasureFor(GiaAdmission::class))->not->toBeNull()
        ->and($lifecycle->erasureFor(GiaResult::class))->not->toBeNull();
});

it('persists debt attempts and GIA results through their canonical foreign keys', function (): void {
    $school = School::factory()->create();
    $student = User::factory()->create();
    $teacher = User::factory()->create();

    app(TenantContext::class)->runFor(new TenantKey('school', $school->id), function () use ($school, $student, $teacher): void {
        $year = AcademicYear::factory()->create(['school_id' => $school->id]);
        $group = ClassGroup::factory()->create(['school_id' => $school->id, 'academic_year_id' => $year->id]);
        $subject = ClassSubject::factory()->create(['school_id' => $school->id, 'class_id' => null, 'group_id' => $group->id, 'discipline_id' => Discipline::factory()]);
        $debt = AcademicDebt::factory()->create(['school_id' => $school->id, 'student_id' => $student->id, 'class_subject_id' => $subject->id, 'academic_year_id' => $year->id, 'created_by' => $teacher->id]);
        AcademicDebtAttempt::factory()->create(['debt_id' => $debt->id, 'attempt_no' => 1]);
        $admission = GiaAdmission::factory()->admitted()->create(['school_id' => $school->id, 'student_id' => $student->id, 'academic_year_id' => $year->id]);
        GiaResult::factory()->create(['school_id' => $school->id, 'student_id' => $student->id, 'admission_id' => $admission->id, 'discipline_id' => $subject->discipline_id]);

        expect(AcademicDebtAttempt::query()->where(column: 'debt_id', operator: '=', value: $debt->id)->count())->toBe(1)
            ->and(GiaResult::query()->where(column: 'admission_id', operator: '=', value: $admission->id)->count())->toBe(1);
    });
});

it('INV107 rejects duplicate third and incorrectly commissioned attempts at the database boundary', function (array $invalid): void {
    /** @var array<string,mixed> $invalid */
    $f = JournalFixture::make();
    JournalFixture::run($f, function () use ($f, $invalid): void {
        $debt = AcademicDebt::factory()->create(['school_id' => $f['school']->id, 'student_id' => $f['student']->id, 'class_subject_id' => $f['subject']->id, 'academic_year_id' => $f['year']->id, 'created_by' => $f['teacher']->id]);
        AcademicDebtAttempt::factory()->create(['debt_id' => $debt->id, 'attempt_no' => 1, 'by_commission' => false]);
        expect(fn () => DB::transaction(fn () => AcademicDebtAttempt::factory()->create(['debt_id' => $debt->id, ...$invalid])))->toThrow(QueryException::class);
        expect(AcademicDebtAttempt::query()->where('debt_id', $debt->id)->count())->toBe(1);
    });
})->with([
    'duplicate first attempt' => [['attempt_no' => 1, 'by_commission' => false]],
    'third attempt' => [['attempt_no' => 3, 'by_commission' => false]],
    'second without commission' => [['attempt_no' => 2, 'by_commission' => false]],
    'first by commission' => [['attempt_no' => 1, 'by_commission' => true]],
]);

it('INV107 enforces the annual deadline and excludes the union of confirmed illness and academic leave', function (): void {
    /** @var TestCase $this */
    $this->travelTo(CarbonImmutable::parse('2026-09-14', 'UTC'));
    $f = JournalFixture::make();
    JournalFixture::run($f, function () use ($f): void {
        $debt = AcademicDebt::factory()->create(['school_id' => $f['school']->id, 'student_id' => $f['student']->id, 'class_subject_id' => $f['subject']->id, 'academic_year_id' => $f['year']->id, 'created_by' => $f['teacher']->id, 'opened_on' => '2025-09-01', 'deadline_on' => '2026-09-01']);
        $service = app(RecordDebtAttempt::class);
        expect(fn () => $service->schedule(debtId: $debt->id, attemptNo: 1, scheduledOn: '2026-09-02', byCommission: false, actorId: $f['teacher']->id))->toThrow(JournalException::class);
        AbsenceEpisode::factory()->create(['school_id' => $f['school']->id, 'student_id' => $f['student']->id, 'starts_on' => '2026-01-01', 'ends_on' => '2026-01-10', 'reason' => 'sick', 'status' => 'confirmed', 'confirmed_by' => $f['teacher']->id, 'confirmed_at' => now()]);
        $enrollment = SchoolEnrollment::query()->where('student_id', $f['student']->id)->firstOrFail();
        EnrollmentLeave::factory()->create(['enrollment_id' => $enrollment->id, 'school_id' => $f['school']->id, 'starts_at' => '2026-01-05', 'ended_at' => '2026-01-16', 'created_by' => $f['teacher']->id]);
        // Fifteen excluded days, not twenty-one: overlapping episodes count only once.
        $first = $service->schedule(debtId: $debt->id, attemptNo: 1, scheduledOn: '2026-09-16', byCommission: false, actorId: $f['teacher']->id);
        $service->record(attemptId: $first->id, heldOn: '2026-09-16', result: 'failed', actorId: $f['teacher']->id);
        expect(fn () => $service->schedule(debtId: $debt->id, attemptNo: 2, scheduledOn: '2026-09-17', byCommission: true, commissionRef: 'commission-1', actorId: $f['teacher']->id))->toThrow(JournalException::class);
        $second = $service->schedule(debtId: $debt->id, attemptNo: 2, scheduledOn: '2026-09-16', byCommission: true, commissionRef: 'commission-1', actorId: $f['teacher']->id);
        expect($second->by_commission)->toBeTrue()->and($debt->refresh()->attempts_used)->toBe(1);
        expect(fn () => $service->record(attemptId: $second->id, heldOn: '2026-09-17', result: 'passed', actorId: $f['teacher']->id))->toThrow(JournalException::class);
        expect(fn () => $service->schedule(debtId: $debt->id, attemptNo: 1, scheduledOn: '2026-09-16', byCommission: false, actorId: $f['student']->id))->toThrow(JournalException::class);
    });
});
