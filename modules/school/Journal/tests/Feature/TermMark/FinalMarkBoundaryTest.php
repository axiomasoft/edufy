<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Contingent\Domain\Models\SchoolEnrollment;
use Contingent\Domain\Models\SchoolStaff;
use Contingent\Domain\Models\StudentEnrollment;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Journal\Application\Ports\Platform\SettingsPort;
use Journal\Contracts\FinalMarkInput;
use Journal\Contracts\JournalException;
use Journal\Contracts\MarkWriter;
use Journal\Contracts\TermMarkFinalizer;
use Journal\Domain\Calculation\TermMarkCalculator;
use Journal\Domain\Models\Mark;
use Journal\Tests\Feature\Marks\JournalFixture;
use SchoolOrg\Domain\Models\AcademicTerm;
use SchoolOrg\Domain\Models\AcademicYear;
use SchoolOrg\Domain\Models\ClassSubject;
use SchoolOrg\Domain\Models\School;
use SchoolOrg\Domain\Models\SchoolClass;
use SchoolOrg\Tests\Support\CanonicalAccount as User;
use SchoolOrg\Tests\Support\EnrollmentFixture;

it('rejects an ambiguous applicable period instead of selecting the first one', function (): void {
    $f = JournalFixture::make();

    JournalFixture::run(fixture: $f, operation: function () use ($f): void {
        AcademicTerm::factory()->create([
            'school_id' => $f['school']->id,
            'academic_year_id' => $f['year']->id,
            'term_type' => 'quarter',
            'number' => 2,
            'starts_on' => $f['term']->starts_on,
            'ends_on' => $f['term']->ends_on,
        ]);

        expect(fn () => app(MarkWriter::class)->record(
            input: JournalFixture::input(fixture: $f),
            actorId: $f['teacher']->id,
        ))->toThrow(JournalException::class, 'ровно один применимый учебный период');
    });
});

it('rejects a mixed teacher batch atomically instead of filtering foreign teaching', function (): void {
    $f = JournalFixture::make();

    JournalFixture::run(fixture: $f, operation: function () use ($f): void {
        app(MarkWriter::class)->record(input: JournalFixture::input(fixture: $f, value: '4'), actorId: $f['teacher']->id);
        $foreign = ClassSubject::factory()->create([
            'school_id' => $f['school']->id,
            'class_id' => $f['class']->id,
            'group_id' => null,
            'teacher_id' => $f['parent']->id,
            'scale_id' => $f['scale']->id,
            'discipline_id' => $f['subject']->discipline_id,
        ]);

        expect(fn () => app(TermMarkFinalizer::class)->finalize(
            studentId: $f['student']->id,
            termId: $f['term']->id,
            classSubjectIds: [$f['subject']->id, $foreign->id],
            actorId: $f['teacher']->id,
            confirmed: true,
        ))->toThrow(JournalException::class);
        expect(Mark::query()->where(column: 'mark_kind', operator: '=', value: 'term')->count())->toBe(0);
    });
});

it('writes year and exam roots against the explicit academic-year carrier and preserves it on correction', function (): void {
    $f = JournalFixture::make();

    JournalFixture::run(fixture: $f, operation: function () use ($f): void {
        $secondTerm = AcademicTerm::factory()->create([
            'school_id' => $f['school']->id,
            'academic_year_id' => $f['year']->id,
            'term_type' => 'quarter',
            'number' => 2,
            'starts_on' => '2026-11-01',
            'ends_on' => '2026-12-31',
        ]);
        foreach ([[$f['term']->id, '4'], [$secondTerm->id, '5']] as [$termId, $value]) {
            Mark::factory()->create([
                'school_id' => $f['school']->id,
                'student_id' => $f['student']->id,
                'class_subject_id' => $f['subject']->id,
                'term_id' => $termId,
                'mark_kind' => 'term',
                'value' => $value,
                'numeric_value' => $value,
                'scale_id' => $f['scale']->id,
                'graded_by' => $f['teacher']->id,
            ]);
        }
        $finalizer = app(TermMarkFinalizer::class);
        $exam = $finalizer->finalizeFinal(new FinalMarkInput(
            studentId: $f['student']->id,
            classSubjectId: $f['subject']->id,
            academicYearId: $f['year']->id,
            kind: 'exam',
            actorId: $f['teacher']->id,
            confirmed: true,
            manualValue: '4',
        ));
        $year = $finalizer->finalizeFinal(new FinalMarkInput(
            studentId: $f['student']->id,
            classSubjectId: $f['subject']->id,
            academicYearId: $f['year']->id,
            kind: 'year',
            actorId: $f['teacher']->id,
            confirmed: true,
            termIds: [$f['term']->id, $secondTerm->id],
            examMarkId: $exam->id,
        ));
        $corrected = $finalizer->correct(markId: $year->id, value: '5', actorId: $f['teacher']->id);

        expect(Mark::query()->findOrFail($year->id)->academic_year_id)->toBe($f['year']->id)
            ->and(Mark::query()->findOrFail($corrected->id)->academic_year_id)->toBe($f['year']->id)
            ->and(Mark::query()->findOrFail($exam->id)->term_id)->toBeNull();
    });
});

it('rejects a final mark for a student outside the historical teaching of the evaluated year', function (string $case): void {
    $f = JournalFixture::make();

    JournalFixture::run(fixture: $f, operation: function () use ($f, $case): void {
        $studentId = match ($case) {
            'adult' => $f['parent']->id,
            'other-class' => foreignClassStudentId(fixture: $f),
            'other-school' => foreignSchoolStudentId(),
        };

        expect(fn () => app(TermMarkFinalizer::class)->finalizeFinal(new FinalMarkInput(
            studentId: $studentId,
            classSubjectId: $f['subject']->id,
            academicYearId: $f['year']->id,
            kind: 'exam',
            actorId: $f['teacher']->id,
            confirmed: true,
            manualValue: '4',
        )))->toThrow(JournalException::class, 'не участвовал в преподавании');
        expect(Mark::query()->where(column: 'mark_kind', operator: '=', value: 'exam')->count())->toBe(0);
    });
})->with(['adult', 'other-class', 'other-school']);

it('rejects a final mark from a teacher who does not own the teaching', function (): void {
    $f = JournalFixture::make();

    JournalFixture::run(fixture: $f, operation: function () use ($f): void {
        $outsider = User::factory()->create();
        SchoolStaff::factory()->create(['school_id' => $f['school']->id, 'user_id' => $outsider->id, 'position' => 'teacher']);

        expect(fn () => app(TermMarkFinalizer::class)->finalizeFinal(new FinalMarkInput(
            studentId: $f['student']->id,
            classSubjectId: $f['subject']->id,
            academicYearId: $f['year']->id,
            kind: 'exam',
            actorId: $outsider->id,
            confirmed: true,
            manualValue: '4',
        )))->toThrow(JournalException::class, 'Запись разрешена учителю преподавания или администратору школы.');
    });
});

it('finalizes a year mark for a student who left after the evaluated year', function (): void {
    $f = JournalFixture::make();
    $this->travelTo(CarbonImmutable::parse('2027-06-15 10:00:00', 'UTC'));

    JournalFixture::run(fixture: $f, operation: function () use ($f): void {
        EnrollmentFixture::run(operation: fn () => StudentEnrollment::query()
            ->where(column: 'student_id', operator: '=', value: $f['student']->id)
            ->where(column: 'class_id', operator: '=', value: $f['class']->id)
            ->update(values: ['left_at' => '2027-06-02', 'is_active' => false]));
        $secondTerm = seedYearTermMarks(fixture: $f);
        $year = app(TermMarkFinalizer::class)->finalizeFinal(new FinalMarkInput(
            studentId: $f['student']->id,
            classSubjectId: $f['subject']->id,
            academicYearId: $f['year']->id,
            kind: 'year',
            actorId: $f['teacher']->id,
            confirmed: true,
            termIds: [$f['term']->id, $secondTerm->id],
        ));

        expect(Mark::query()->findOrFail($year->id)->student_id)->toBe($f['student']->id)
            ->and(Mark::query()->findOrFail($year->id)->value)->toBe('5')
            ->and(Mark::query()->findOrFail($year->id)->numeric_value)->toBe('5.00');
    });
});

it('uses the effective exam leaf for exam_weighted year and does not double-count corrections', function (): void {
    $f = JournalFixture::make();

    JournalFixture::run(fixture: $f, operation: function () use ($f): void {
        $secondTerm = seedYearTermMarks(fixture: $f);
        $finalizer = app(TermMarkFinalizer::class);
        $exam = $finalizer->finalizeFinal(new FinalMarkInput(
            studentId: $f['student']->id,
            classSubjectId: $f['subject']->id,
            academicYearId: $f['year']->id,
            kind: 'exam',
            actorId: $f['teacher']->id,
            confirmed: true,
            manualValue: '2',
        ));
        $firstCorrection = $finalizer->correct(markId: $exam->id, value: '4', actorId: $f['teacher']->id);
        $leaf = $finalizer->correct(markId: $firstCorrection->id, value: '5', actorId: $f['teacher']->id);
        expect($firstCorrection->rootId)->toBe($exam->id)
            ->and($leaf->rootId)->toBe($exam->id)
            ->and($leaf->correctsMarkId)->toBe($firstCorrection->id)
            ->and(Mark::query()->where(column: 'mark_kind', operator: '=', value: 'exam')->count())->toBe(3)
            ->and(Mark::query()->where(column: 'mark_kind', operator: '=', value: 'exam')->whereNull('corrects_mark_id')->count())->toBe(1);

        app(SettingsPort::class)->put(key: 'jrn.year_calculation_method', level: 'school', scopeId: $f['school']->id, value: 'exam_weighted');
        $year = $finalizer->finalizeFinal(new FinalMarkInput(
            studentId: $f['student']->id,
            classSubjectId: $f['subject']->id,
            academicYearId: $f['year']->id,
            kind: 'year',
            actorId: $f['teacher']->id,
            confirmed: true,
            termIds: [$f['term']->id, $secondTerm->id],
            examMarkId: $exam->id,
        ));
        $row = Mark::query()->findOrFail($year->id);

        expect($row->value)->toBe('5')->and($row->numeric_value)->toBe('5.00')
            ->and((new TermMarkCalculator)->year(
                scale: $f['scale'],
                numerics: ['4', '5'],
                rounding: 'round_half_up',
                method: 'exam_weighted',
                examNumericValue: '2',
                examWeight: '0.2',
            )->value)->toBe('4')
            ->and(fn () => $finalizer->finalizeFinal(new FinalMarkInput(
                studentId: $f['student']->id,
                classSubjectId: $f['subject']->id,
                academicYearId: $f['year']->id,
                kind: 'exam',
                actorId: $f['teacher']->id,
                confirmed: true,
                manualValue: '3',
            )))->toThrow(JournalException::class, 'изменение возможно только коррекцией');
    });
});

function seedYearTermMarks(array $fixture): AcademicTerm
{
    $secondTerm = AcademicTerm::factory()->create([
        'school_id' => $fixture['school']->id,
        'academic_year_id' => $fixture['year']->id,
        'term_type' => 'quarter',
        'number' => 2,
        'starts_on' => '2026-11-01',
        'ends_on' => '2026-12-31',
    ]);
    foreach ([[$fixture['term']->id, '4'], [$secondTerm->id, '5']] as [$termId, $value]) {
        Mark::factory()->create([
            'school_id' => $fixture['school']->id,
            'student_id' => $fixture['student']->id,
            'class_subject_id' => $fixture['subject']->id,
            'term_id' => $termId,
            'mark_kind' => 'term',
            'value' => $value,
            'numeric_value' => $value,
            'scale_id' => $fixture['scale']->id,
            'graded_by' => $fixture['teacher']->id,
        ]);
    }

    return $secondTerm;
}

function foreignClassStudentId(array $fixture): string
{
    $student = User::factory()->create();
    $class = SchoolClass::factory()->create([
        'school_id' => $fixture['school']->id,
        'academic_year_id' => $fixture['year']->id,
    ]);
    EnrollmentFixture::run(operation: function () use ($fixture, $student, $class): void {
        SchoolEnrollment::factory()->create(['school_id' => $fixture['school']->id, 'student_id' => $student->id, 'enrolled_at' => '2026-09-01']);
        StudentEnrollment::factory()->create(['school_id' => $fixture['school']->id, 'student_id' => $student->id, 'class_id' => $class->id, 'enrolled_at' => '2026-09-01']);
    });

    return $student->id;
}

function foreignSchoolStudentId(): string
{
    return app(TenantContext::class)->runFor(TenantKey::platform(), operation: function (): string {
        $school = School::factory()->create();
        $student = User::factory()->create();

        return app(TenantContext::class)->runFor(new TenantKey('school', $school->id), function () use ($school, $student): string {
            $year = AcademicYear::factory()->create(['school_id' => $school->id]);
            $class = SchoolClass::factory()->create(['school_id' => $school->id, 'academic_year_id' => $year->id]);
            EnrollmentFixture::run(operation: function () use ($school, $student, $class): void {
                SchoolEnrollment::factory()->create(['school_id' => $school->id, 'student_id' => $student->id, 'enrolled_at' => '2026-09-01']);
                StudentEnrollment::factory()->create(['school_id' => $school->id, 'student_id' => $student->id, 'class_id' => $class->id, 'enrolled_at' => '2026-09-01']);
            });

            return $student->id;
        });
    });
}
