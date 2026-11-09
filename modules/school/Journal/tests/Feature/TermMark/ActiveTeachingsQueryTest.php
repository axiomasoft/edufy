<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Contingent\Domain\Models\StudentEnrollment;
use Journal\Domain\Queries\ActiveTeachingsQuery;
use Journal\Tests\Feature\Marks\JournalFixture;
use SchoolOrg\Domain\Models\ClassGroup;
use SchoolOrg\Domain\Models\ClassGroupMember;
use SchoolOrg\Domain\Models\ClassSubject;
use SchoolOrg\Domain\Models\SchoolClass;
use SchoolOrg\Tests\Support\EnrollmentFixture;

it('Inv23 includes a teaching attached to a group when membership overlapped the term', function (): void {
    $f = JournalFixture::make(conduct: false);
    JournalFixture::run(fixture: $f, operation: function () use ($f): void {
        $group = ClassGroup::factory()->create(['school_id' => $f['school']->id, 'academic_year_id' => $f['year']->id]);
        $groupSubject = ClassSubject::factory()->create([
            'school_id' => $f['school']->id,
            'class_id' => null,
            'group_id' => $group->id,
            'discipline_id' => $f['subject']->discipline_id,
            'teacher_id' => $f['teacher']->id,
            'scale_id' => $f['scale']->id,
        ]);
        ClassGroupMember::factory()->create([
            'school_id' => $f['school']->id,
            'group_id' => $group->id,
            'student_id' => $f['student']->id,
            'joined_at' => '2026-09-01',
            'left_at' => '2026-09-20',
        ]);

        expect(app(ActiveTeachingsQuery::class)->ids(studentId: $f['student']->id, termId: $f['term']->id))
            ->toContain($f['subject']->id, $groupSubject->id);
    });
});

it('Inv23 includes teachings from both classes after a mid-term transfer', function (): void {
    $f = JournalFixture::make(conduct: false);
    JournalFixture::run(fixture: $f, operation: function () use ($f): void {
        EnrollmentFixture::run(operation: fn () => StudentEnrollment::query()
            ->where(column: 'student_id', operator: '=', value: $f['student']->id)
            ->where(column: 'class_id', operator: '=', value: $f['class']->id)
            ->update(values: ['left_at' => '2026-09-15', 'is_active' => false]));
        $nextClass = SchoolClass::factory()->create([
            'school_id' => $f['school']->id,
            'academic_year_id' => $f['year']->id,
        ]);
        StudentEnrollment::factory()->create([
            'school_id' => $f['school']->id,
            'student_id' => $f['student']->id,
            'class_id' => $nextClass->id,
            'enrolled_at' => '2026-09-16',
        ]);
        $nextSubject = ClassSubject::factory()->create([
            'school_id' => $f['school']->id,
            'class_id' => $nextClass->id,
            'group_id' => null,
            'discipline_id' => $f['subject']->discipline_id,
            'teacher_id' => $f['teacher']->id,
            'scale_id' => $f['scale']->id,
        ]);

        expect(app(ActiveTeachingsQuery::class)->ids(studentId: $f['student']->id, termId: $f['term']->id))
            ->toContain($f['subject']->id, $nextSubject->id);
    });
});

it('Inv23 includes a teaching for the academic year after the student has already left', function (): void {
    $f = JournalFixture::make(conduct: false);
    $this->travelTo(CarbonImmutable::parse('2027-06-15 10:00:00', 'UTC'));
    JournalFixture::run(fixture: $f, operation: function () use ($f): void {
        EnrollmentFixture::run(operation: fn () => StudentEnrollment::query()
            ->where(column: 'student_id', operator: '=', value: $f['student']->id)
            ->where(column: 'class_id', operator: '=', value: $f['class']->id)
            ->update(values: ['left_at' => '2027-06-02', 'is_active' => false]));

        expect(app(ActiveTeachingsQuery::class)->idsForYear(studentId: $f['student']->id, academicYearId: $f['year']->id))
            ->toContain($f['subject']->id);
    });
});
