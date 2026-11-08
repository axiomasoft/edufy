<?php

declare(strict_types=1);

namespace Analytics\Tests\Feature\Boundary;

use Analytics\Contracts\AuthoritativeSchoolFacts;
use Analytics\Contracts\AuthoritativeSchoolFactsAuthority;
use Analytics\Infrastructure\Unavailable\Domain\UnavailableAuthoritativeSchoolFactsAuthority;
use Analytics\Tests\Support\SyntheticAuthoritativeSchoolFactsAuthority;
use Contingent\Domain\Models\EducationDocument;
use Contingent\Domain\Models\SchoolEnrollment;
use Contingent\Domain\Models\SchoolStaff;
use Contingent\Domain\Models\StudentEnrollment;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Testing\ServiceTestCase;
use Edufy\Tools\Testing\CanonicalReferenceDouble;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Journal\Domain\Models\GiaAdmission;
use Journal\Domain\Models\GiaResult;
use LogicException;
use SchoolOrg\Contracts\ReportingCapture;
use SchoolOrg\Domain\Models\AcademicYear;
use SchoolOrg\Domain\Models\Discipline;
use SchoolOrg\Domain\Models\School;
use SchoolOrg\Domain\Models\SchoolClass;

/**
 * H03 producer boundary on guarded PG16: default authority is fail-closed (M4/M5/M6/M8),
 * while SyntheticAuthoritativeSchoolFactsAuthority exercises opening baseline, period closure,
 * and automatic closure invalidation when any SchoolOrg/Contingent/Journal capture cursor advances.
 */
final class AuthoritativeSchoolFactsTest extends ServiceTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->artisan('migrate:fresh')->assertSuccessful();
        CanonicalReferenceDouble::accept();
    }

    public function test_default_production_authority_fails_closed_for_period_qualification_and_session_open(): void
    {
        $school = School::factory()->create();
        $this->assertInstanceOf(
            UnavailableAuthoritativeSchoolFactsAuthority::class,
            app(AuthoritativeSchoolFactsAuthority::class),
        );

        $service = app(AuthoritativeSchoolFacts::class);
        try {
            $service->qualifySchoolPeriod($school->id, 'annual', '2026-06-30', '2026-06-30', 1);
            $this->fail('Default production authority must fail closed when M4/M5/M6/M8 are unattached.');
        } catch (LogicException $e) {
            $this->assertStringContainsString('M4/M5/M6/M8', $e->getMessage());
        }

        try {
            $service->open('government', 'req-1', (string) Str::uuid7(), [
                'kind' => 'annual',
                'from' => '2026-06-30',
                'to' => '2026-06-30',
                'school_id' => $school->id,
                'form_version' => '483/2025-09-16',
                'algorithm_version' => 'oo1-483-v2',
                'min_cell' => 1,
            ]);
            $this->fail('Default production authority must fail closed on source session open.');
        } catch (LogicException $e) {
            $this->assertStringContainsString('M4/M5/M6/M8', $e->getMessage());
        }
    }

    public function test_period_qualification_tracks_opening_baseline_closure_cut_and_pg16_capture_invalidation(): void
    {
        $authority = new SyntheticAuthoritativeSchoolFactsAuthority;
        $this->app->instance(AuthoritativeSchoolFactsAuthority::class, $authority);

        $school = School::factory()->create();
        $authority->setSchoolOpeningBaseline($school->id, '2025-10-01');

        app(TenantContext::class)->runFor(new TenantKey('school', $school->id), function () use ($school): void {
            $year = AcademicYear::factory()->create([
                'school_id' => $school->id,
                'name' => '2025/2026',
                'starts_on' => '2025-09-01',
                'ends_on' => '2026-08-31',
            ]);
            $class = SchoolClass::factory()->create([
                'school_id' => $school->id,
                'academic_year_id' => $year->id,
                'grade' => 9,
            ]);
            $enrollment = SchoolEnrollment::factory()->create([
                'school_id' => $school->id,
                'enrolled_at' => '2025-09-01',
                'status' => 'active',
            ]);
            StudentEnrollment::factory()->create([
                'school_id' => $school->id,
                'student_id' => $enrollment->student_id,
                'class_id' => $class->id,
                'enrolled_at' => '2025-09-01',
                'is_active' => true,
            ]);
            SchoolStaff::factory()->create([
                'school_id' => $school->id,
                'hired_at' => '2025-09-01',
                'is_active' => true,
                'qualification_category' => 'highest',
                'category_assigned_on' => '2025-09-01',
            ]);
            $discipline = Discipline::factory()->create();
            $admission = GiaAdmission::factory()->admitted()->create([
                'school_id' => $school->id,
                'student_id' => $enrollment->student_id,
                'academic_year_id' => $year->id,
                'decided_on' => '2026-05-15',
            ]);
            GiaResult::factory()->create([
                'school_id' => $school->id,
                'admission_id' => $admission->id,
                'student_id' => $enrollment->student_id,
                'discipline_id' => $discipline->id,
                'held_on' => '2026-06-10',
                'passed' => true,
            ]);
            EducationDocument::factory()->create([
                'school_id' => $school->id,
                'student_id' => $enrollment->student_id,
                'academic_year_id' => $year->id,
                'doc_kind' => 'certificate',
                'issued_on' => '2026-06-25',
                'with_honors' => true,
            ]);
        });

        $service = app(AuthoritativeSchoolFacts::class);

        $beforeBaseline = $service->qualifySchoolPeriod($school->id, 'annual', '2025-09-01', '2026-06-30', 1);
        $this->assertSame('unknown_before', $beforeBaseline['coverage']['completeness']);
        $this->assertContains('contingent_counts:before_verified_opening_baseline', $beforeBaseline['coverage']['gaps']);

        $authority->setSchoolOpeningBaseline($school->id, '2025-09-01');
        $unclosed = $service->qualifySchoolPeriod($school->id, 'annual', '2026-06-30', '2026-06-30', 1);
        $this->assertSame('partial', $unclosed['coverage']['completeness']);
        $this->assertContains('contingent_counts:period_not_closed', $unclosed['coverage']['gaps']);

        $closedCut = app(ReportingCapture::class)->capture();
        $authority->closeAllAnnualPeriods($school->id, '2026-06-30', $closedCut);

        $complete = $service->qualifySchoolPeriod($school->id, 'annual', '2026-06-30', '2026-06-30', 1);
        $this->assertSame('complete', $complete['coverage']['completeness']);
        $this->assertSame([], $complete['coverage']['gaps']);
        $this->assertSame(1, $complete['aggregate']['facts']['contingent_counts']['students_total']);
        $this->assertSame(1, $complete['aggregate']['facts']['report_counts']['gia_participants_count']);
        $this->assertSame(1, $complete['aggregate']['facts']['report_counts']['certificates_with_honors_count']);

        // Mutating a captured table in PG16 after the closure cut automatically invalidates period closure.
        app(TenantContext::class)->runFor(new TenantKey('school', $school->id), function () use ($school): void {
            SchoolStaff::factory()->create([
                'school_id' => $school->id,
                'hired_at' => '2026-01-15',
                'is_active' => true,
            ]);
        });

        $invalidated = $service->qualifySchoolPeriod($school->id, 'annual', '2026-06-30', '2026-06-30', 1);
        $this->assertSame('partial', $invalidated['coverage']['completeness']);
        $this->assertContains('contingent_counts:period_closure_invalidated_by_capture_change', $invalidated['coverage']['gaps']);
        $this->assertSame('partial', $invalidated['coverage']['datasets']['contingent_counts']['completeness']);
        $this->assertSame('partial', $invalidated['coverage']['datasets']['report_counts']['completeness']);

        // Source session operations must run outside a SQL transaction.
        try {
            DB::transaction(fn () => $service->qualifySchoolPeriod($school->id, 'annual', '2026-06-30', '2026-06-30', 1));
            $this->fail('Expected transaction level check to reject call inside DB::transaction.');
        } catch (LogicException $e) {
            $this->assertStringContainsString('outside a SQL transaction', $e->getMessage());
        }
    }
}
