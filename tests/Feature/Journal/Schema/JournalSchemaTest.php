<?php

declare(strict_types=1);

use Identity\Domain\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Journal\Database\Seeders\GradeScalePresetSeeder;
use Journal\Domain\Models\Assignment;
use Journal\Domain\Models\GradeScale;
use Journal\Domain\Models\Mark;
use Journal\Domain\Models\Submission;
use Platform\Contracts\TenantContext;
use SchoolOrg\Domain\Models\AcademicTerm;
use SchoolOrg\Domain\Models\AcademicYear;
use SchoolOrg\Domain\Models\ClassGroup;
use SchoolOrg\Domain\Models\ClassSubject;
use SchoolOrg\Domain\Models\Discipline;
use SchoolOrg\Domain\Models\School;

it('creates the eight journal and assignment carriers with their hot-query indexes', function (): void {
    foreach (['jrn_grade_scales', 'jrn_grade_categories', 'lsn_assignments', 'jrn_submissions', 'jrn_marks', 'jrn_mark_disputes', 'jrn_attendance', 'jrn_behavior_notes'] as $table) {
        expect(Schema::hasTable(table: $table))->toBeTrue();
    }

    $indexes = collect(DB::select("SELECT indexname FROM pg_indexes WHERE schemaname = 'public'"))->pluck('indexname')->all();

    expect($indexes)->toContain(
        'jrn_marks_school_subject_term_student_idx',
        'jrn_marks_school_created_idx',
        'jrn_submissions_student_id_status_index',
        'jrn_submissions_assignment_id_status_index',
        'jrn_attendance_school_date_idx',
        'jrn_marks_corrects_mark_uniq',
        'jrn_marks_term_root_uniq',
        'jrn_marks_year_exam_root_uniq',
    );
});

it('adds the journal cross-table foreign keys and seeds platform scales idempotently', function (): void {
    $foreignKeys = collect(DB::select("SELECT conname FROM pg_constraint WHERE contype = 'f'"))->pluck('conname')->all();

    expect($foreignKeys)->toContain('idt_class_subjects_scale_id_foreign', 'jrn_marks_submission_id_foreign', 'jrn_submissions_mark_id_foreign');

    app(GradeScalePresetSeeder::class)->run();
    app(GradeScalePresetSeeder::class)->run();

    $count = app(TenantContext::class)->runPlatform(
        operation: fn (): int => GradeScale::query()->count(),
    );

    expect($count)->toBe(7);
});

it('enforces one correction leaf in PostgreSQL', function (): void {
    $school = School::factory()->create();
    $student = User::factory()->create();
    $teacher = User::factory()->create();

    app(TenantContext::class)->runForSchool(schoolId: $school->id, operation: function () use ($school, $student, $teacher): void {
        $year = AcademicYear::factory()->create(['school_id' => $school->id]);
        $group = ClassGroup::factory()->create(['school_id' => $school->id, 'academic_year_id' => $year->id]);
        $subject = ClassSubject::factory()->create(['school_id' => $school->id, 'class_id' => null, 'group_id' => $group->id, 'discipline_id' => Discipline::factory()]);
        $scale = GradeScale::factory()->create(['school_id' => $school->id]);
        $original = Mark::factory()->create(['school_id' => $school->id, 'student_id' => $student->id, 'class_subject_id' => $subject->id, 'scale_id' => $scale->id, 'graded_by' => $teacher->id]);

        Mark::factory()->create(['school_id' => $school->id, 'student_id' => $student->id, 'class_subject_id' => $subject->id, 'scale_id' => $scale->id, 'graded_by' => $teacher->id, 'corrects_mark_id' => $original->id]);

        expect(fn () => DB::transaction(callback: fn () => Mark::factory()->create(['school_id' => $school->id, 'student_id' => $student->id, 'class_subject_id' => $subject->id, 'scale_id' => $scale->id, 'graded_by' => $teacher->id, 'corrects_mark_id' => $original->id])))->toThrow(UniqueConstraintViolationException::class);
    });
});

it('enforces one terminal mark in a term slot in PostgreSQL', function (): void {
    $school = School::factory()->create();
    $student = User::factory()->create();
    $teacher = User::factory()->create();

    app(TenantContext::class)->runForSchool(schoolId: $school->id, operation: function () use ($school, $student, $teacher): void {
        $year = AcademicYear::factory()->create(['school_id' => $school->id]);
        $group = ClassGroup::factory()->create(['school_id' => $school->id, 'academic_year_id' => $year->id]);
        $subject = ClassSubject::factory()->create(['school_id' => $school->id, 'class_id' => null, 'group_id' => $group->id, 'discipline_id' => Discipline::factory()]);
        $term = AcademicTerm::factory()->create(['school_id' => $school->id, 'academic_year_id' => $year->id]);
        $scale = GradeScale::factory()->create(['school_id' => $school->id]);

        Mark::factory()->create(['school_id' => $school->id, 'student_id' => $student->id, 'class_subject_id' => $subject->id, 'scale_id' => $scale->id, 'graded_by' => $teacher->id, 'term_id' => $term->id, 'mark_kind' => 'term']);

        expect(fn () => DB::transaction(callback: fn () => Mark::factory()->create(['school_id' => $school->id, 'student_id' => $student->id, 'class_subject_id' => $subject->id, 'scale_id' => $scale->id, 'graded_by' => $teacher->id, 'term_id' => $term->id, 'mark_kind' => 'term'])))->toThrow(UniqueConstraintViolationException::class);
    });
});

it('isolates assignments and submissions by their denormalized school identifier', function (): void {
    $schoolA = School::factory()->create();
    $schoolB = School::factory()->create();

    app(TenantContext::class)->runForSchool(schoolId: $schoolB->id, operation: function () use ($schoolB): void {
        $assignment = Assignment::factory()->create(['school_id' => $schoolB->id]);
        Submission::factory()->create(['school_id' => $schoolB->id, 'assignment_id' => $assignment->id]);
    });

    app(TenantContext::class)->runForSchool(schoolId: $schoolA->id, operation: function (): void {
        expect(Assignment::query()->count())->toBe(0)
            ->and(Submission::query()->count())->toBe(0);
    });
});
