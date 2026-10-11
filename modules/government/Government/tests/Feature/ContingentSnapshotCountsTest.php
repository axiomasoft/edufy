<?php

declare(strict_types=1);

namespace Government\Tests\Feature;

use Contingent\Contracts\ClassTransferProcess;
use Contingent\Domain\Models\EducationDocument;
use Contingent\Domain\Models\SchoolStaff;
use Database\Seeders\SetDefinitionsSeeder;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Government\Domain\Models\Ministry;
use Government\Domain\Models\SchoolMinistryHistory;
use Government\Domain\Reporting\Schema\PayloadSchemaValidator;
use Government\Domain\Reporting\Services\ContingentSnapshotBuilder;
use Identity\Domain\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use Journal\Domain\Models\GiaAdmission;
use Journal\Domain\Models\GiaResult;
use Platform\Database\Seeders\SetScopeLevelsSeeder;
use SchoolOrg\Domain\Models\Discipline;
use SchoolOrg\Domain\Models\SchoolClass;
use Tests\Support\EnrollmentOrderFixture;
use Tests\System\Fixtures\SchoolOrgScopeLevelsSeeder;
use Tests\TestCase;

require_once dirname(__DIR__, 5).'/modules/school/Contingent/tests/Feature/Enrollment/bootstrap.php';

final class ContingentSnapshotCountsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([SetScopeLevelsSeeder::class, SchoolOrgScopeLevelsSeeder::class, SetDefinitionsSeeder::class]);
    }

    public function test_counts_students_in_the_same_grade_without_counting_classes_or_foreign_school_memberships(): void
    {
        $fixture = enrollmentFixture();
        activateEnrollmentFixture($fixture, enrolledAt: '2026-09-01');
        $second = [...$fixture, 'student' => User::factory()->create()];
        activateEnrollmentFixture($second, enrolledAt: '2026-09-01');
        $foreign = enrollmentFixture();
        activateEnrollmentFixture($foreign, enrolledAt: '2026-09-01');
        $ministry = Ministry::factory()->create();
        app(TenantContext::class)->runFor(new TenantKey('school', $fixture['school']->id), fn () => SchoolMinistryHistory::factory()->create(['school_id' => $fixture['school']->id, 'ministry_id' => $ministry->id, 'valid_from' => '2026-09-01', 'valid_to' => null]));

        $snapshot = app(ContingentSnapshotBuilder::class)->buildAnnual(
            schoolId: $fixture['school']->id, snapshotDate: '2026-09-20', ministryId: $ministry->id,
        );

        $this->assertSame(2, $snapshot->students_total);
        $this->assertSame(['7' => 2], $snapshot->students_by_grade);
        $this->assertSame(2, $snapshot->admissions_count);
        $this->assertSame(0, $snapshot->withdrawals_count);
        $this->assertSame(0, $snapshot->graduates_count);
    }

    public function test_historical_grade_counts_use_membership_on_the_snapshot_date_after_a_later_class_transfer(): void
    {
        $fixture = enrollmentFixture();
        $active = activateEnrollmentFixture($fixture, enrolledAt: '2026-09-01');
        app(TenantContext::class)->runFor(new TenantKey('school', $fixture['school']->id), function () use ($fixture, $active): void {
            $target = SchoolClass::factory()->create([
                'school_id' => $fixture['school']->id, 'academic_year_id' => $fixture['class']->academic_year_id,
                'name' => '7B', 'grade' => 7,
            ]);
            $process = app(ClassTransferProcess::class);
            $id = $process->request(
                payload: ['from_class_enrollment_id' => $active->classEnrollmentId, 'to_class_id' => $target->id],
                actorId: $fixture['actor']->id,
            );
            $process->fire(edge: 'class_transfer.approve', transferId: $id, payload: [], actorId: $fixture['actor']->id);
            $process->fire(
                edge: 'class_transfer.execute', transferId: $id,
                payload: EnrollmentOrderFixture::payload(['enrolled_at' => '2026-09-21'], edge: 'class_transfer.execute', subjectId: $id),
                actorId: $fixture['actor']->id,
            );
        });
        $ministry = Ministry::factory()->create();
        app(TenantContext::class)->runFor(new TenantKey('school', $fixture['school']->id), fn () => SchoolMinistryHistory::factory()->create(['school_id' => $fixture['school']->id, 'ministry_id' => $ministry->id, 'valid_from' => '2026-09-01', 'valid_to' => null]));
        $builder = app(ContingentSnapshotBuilder::class);
        $before = $builder->buildAnnual(schoolId: $fixture['school']->id, snapshotDate: '2026-09-20', ministryId: $ministry->id);
        $after = $builder->buildAnnual(schoolId: $fixture['school']->id, snapshotDate: '2026-09-21', ministryId: $ministry->id);

        $this->assertSame(1, $before->students_total);
        $this->assertSame(['7' => 1], $before->students_by_grade);
        $this->assertSame(1, $after->students_total);
        $this->assertSame(['7' => 1], $after->students_by_grade);
    }

    public function test_report_counters_come_from_current_school_year_carriers_and_keep_unknown_staff_separate(): void
    {
        $f = enrollmentFixture();
        $ministry = Ministry::factory()->create();
        app(TenantContext::class)->runFor(new TenantKey('school', $f['school']->id), function () use ($f, $ministry): void {
            SchoolMinistryHistory::factory()->create(['school_id' => $f['school']->id, 'ministry_id' => $ministry->id, 'valid_from' => '2026-09-01']);
            $students = [$f['student'], User::factory()->create()];
            foreach ($students as $i => $student) {
                $admission = GiaAdmission::factory()->admitted()->create(['school_id' => $f['school']->id, 'student_id' => $student->id, 'academic_year_id' => $f['class']->academic_year_id, 'decided_on' => '2026-09-05']);
                $discipline = Discipline::factory()->create();
                GiaResult::factory()->create(['school_id' => $f['school']->id, 'student_id' => $student->id, 'admission_id' => $admission->id, 'discipline_id' => $discipline->id, 'held_on' => '2026-09-10', 'passed' => false]);
                GiaResult::factory()->create(['school_id' => $f['school']->id, 'student_id' => $student->id, 'admission_id' => $admission->id, 'discipline_id' => $discipline->id, 'attempt' => 2, 'held_on' => '2026-09-15', 'passed' => $i === 0]);
                EducationDocument::factory()->create(['school_id' => $f['school']->id, 'student_id' => $student->id, 'academic_year_id' => $f['class']->academic_year_id, 'issued_by' => $f['actor']->id, 'issued_on' => '2026-09-16', 'with_honors' => $i === 0]);
            }
            GiaAdmission::factory()->admitted()->create(['school_id' => $f['school']->id, 'academic_year_id' => $f['class']->academic_year_id, 'decided_on' => '2026-09-21']);
            EducationDocument::factory()->create(['school_id' => $f['school']->id, 'academic_year_id' => $f['class']->academic_year_id, 'issued_by' => $f['actor']->id, 'issued_on' => '2026-09-21']);
            foreach ([['highest', 'higher_pedagogical'], ['none', 'higher_other'], [null, null]] as [$category, $education]) {
                SchoolStaff::factory()->create(['school_id' => $f['school']->id, 'user_id' => User::factory()->create()->id, 'hired_at' => '2026-09-01', 'qualification_category' => $category, 'education_level' => $education]);
            }
            SchoolStaff::factory()->create(['school_id' => $f['school']->id, 'user_id' => User::factory()->create()->id, 'hired_at' => '2026-09-21', 'qualification_category' => 'highest']);
        });
        $foreign = enrollmentFixture();
        app(TenantContext::class)->runFor(new TenantKey('school', $foreign['school']->id), function () use ($foreign): void {
            GiaAdmission::factory()->admitted()->create(['school_id' => $foreign['school']->id, 'academic_year_id' => $foreign['class']->academic_year_id, 'decided_on' => '2026-09-05']);
            EducationDocument::factory()->create(['school_id' => $foreign['school']->id, 'academic_year_id' => $foreign['class']->academic_year_id, 'issued_by' => $foreign['actor']->id, 'issued_on' => '2026-09-16', 'with_honors' => true]);
        });
        $snapshot = app(ContingentSnapshotBuilder::class)->buildAnnual(schoolId: $f['school']->id, snapshotDate: '2026-09-20', ministryId: $ministry->id);
        $this->assertSame(2, $snapshot->gia_participants_count);
        $this->assertSame(1, $snapshot->gia_passed_count);
        $this->assertSame(2, $snapshot->certificates_issued_count);
        $this->assertSame(1, $snapshot->certificates_with_honors_count);
        $this->assertIsArray($snapshot->staff_by_category);
        $this->assertArrayHasKey('qualification_category', $snapshot->staff_by_category);
        $this->assertArrayHasKey('education_level', $snapshot->staff_by_category);
        $this->assertSame(1, $snapshot->staff_by_category['qualification_category']['highest']);
        $this->assertSame(1, $snapshot->staff_by_category['qualification_category']['none']);
        $this->assertGreaterThanOrEqual(1, $snapshot->staff_by_category['qualification_category']['unknown']);
        $this->assertSame(1, $snapshot->staff_by_category['education_level']['higher_pedagogical']);
        $this->assertSame($snapshot->staff_total, array_sum($snapshot->staff_by_category['qualification_category']));
        foreach (['section2_buildings_count', 'section2_rooms_count', 'section2_textbooks_provided_percent'] as $field) {
            try {
                app(PayloadSchemaValidator::class)->assertValid([$field => 1]);
                $this->fail('Section 2 data accepted.');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->expectException(\LogicException::class);
        app(ContingentSnapshotBuilder::class)->buildAnnual(schoolId: $f['school']->id, snapshotDate: '2026-09-22', ministryId: Ministry::factory()->create()->id);
    }
}
