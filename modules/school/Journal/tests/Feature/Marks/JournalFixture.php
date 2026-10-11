<?php

declare(strict_types=1);

namespace Journal\Tests\Feature\Marks;

use Contingent\Domain\Models\SchoolEnrollment;
use Contingent\Domain\Models\SchoolStaff;
use Contingent\Domain\Models\StudentEnrollment;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Journal\Contracts\ClassSessionWriter;
use Journal\Contracts\MarkInput;
use Journal\Domain\Models\ClassSession;
use Journal\Domain\Models\GradeScale;
use Journal\Tests\Support\ScriptedAccountHistory;
use Journal\Tests\Support\ScriptedFiles;
use SchoolOrg\Domain\Models\AcademicTerm;
use SchoolOrg\Domain\Models\AcademicYear;
use SchoolOrg\Domain\Models\ClassSubject;
use SchoolOrg\Domain\Models\Discipline;
use SchoolOrg\Domain\Models\School;
use SchoolOrg\Domain\Models\SchoolClass;
use SchoolOrg\Tests\Support\CanonicalAccount as User;
use SchoolOrg\Tests\Support\EnrollmentFixture;
use SchoolOrg\Tests\Support\ParentLinks;
use SchoolOrg\Tests\Support\SchoolPolicy;

/** @phpstan-type Fixture array{school: School, year: AcademicYear, class: SchoolClass, teacher: User, student: User, parent: User, scale: GradeScale, subject: ClassSubject, term: AcademicTerm, session: ClassSession} */
final class JournalFixture
{
    /** @return Fixture */
    public static function make(bool $conduct = true): array
    {
        SchoolPolicy::forEverySchool();
        // C1.1: the Files owner (session/attestation archival holds) is scripted for every Journal scenario.
        ScriptedFiles::current();
        // C1.1: account history (identity.canonical_account_resolver.history_ids) is scripted; the owner has no handler.
        ScriptedAccountHistory::current();
        $school = School::factory()->create();

        return app(TenantContext::class)->runFor(new TenantKey('school', $school->id), function () use ($school, $conduct): array {
            $year = AcademicYear::factory()->create(['school_id' => $school->id]);
            $teacher = User::factory()->create();
            $student = User::factory()->create();
            $parent = User::factory()->create();
            $staff = SchoolStaff::factory()->create(['school_id' => $school->id, 'user_id' => $teacher->id, 'position' => 'teacher']);
            $class = SchoolClass::factory()->create(['school_id' => $school->id, 'academic_year_id' => $year->id, 'homeroom_staff_id' => $staff->id]);
            EnrollmentFixture::run(operation: function () use ($school, $class, $student): void {
                SchoolEnrollment::factory()->create(['school_id' => $school->id, 'student_id' => $student->id, 'enrolled_at' => '2026-09-01']);
                StudentEnrollment::factory()->create(['school_id' => $school->id, 'student_id' => $student->id, 'class_id' => $class->id, 'enrolled_at' => '2026-09-01']);
            });
            ParentLinks::link(parentId: $parent->id, studentId: $student->id);
            $scale = GradeScale::factory()->create(['school_id' => $school->id, 'scale_type' => 'numeric_5', 'config' => ['values' => ['1', '2', '3', '4', '5']]]);
            $subject = ClassSubject::factory()->create(['school_id' => $school->id, 'class_id' => $class->id, 'group_id' => null, 'teacher_id' => $teacher->id, 'scale_id' => $scale->id, 'discipline_id' => Discipline::factory()]);
            $term = AcademicTerm::factory()->create(['school_id' => $school->id, 'academic_year_id' => $year->id]);
            $session = ClassSession::factory()->create(['school_id' => $school->id, 'class_subject_id' => $subject->id, 'planned_teacher_id' => $teacher->id]);
            if ($conduct) {
                app(ClassSessionWriter::class)->conduct(sessionId: $session->id, actorId: $teacher->id, topic: 'Тема урока');
            }

            return compact('school', 'year', 'class', 'teacher', 'student', 'parent', 'scale', 'subject', 'term', 'session');
        });
    }

    /** @param Fixture $fixture */
    public static function input(array $fixture, string $value = '3'): MarkInput
    {
        return new MarkInput(studentId: $fixture['student']->id, classSubjectId: $fixture['subject']->id, kind: 'current', value: $value, scaleId: $fixture['scale']->id, classSessionId: $fixture['session']->id, termId: $fixture['term']->id);
    }

    /** @template T
     * @param  Fixture  $fixture
     * @param  callable(): T  $operation
     * @return T
     */
    public static function run(array $fixture, callable $operation): mixed
    {
        return app(TenantContext::class)->runFor(new TenantKey('school', $fixture['school']->id), $operation);
    }
}
