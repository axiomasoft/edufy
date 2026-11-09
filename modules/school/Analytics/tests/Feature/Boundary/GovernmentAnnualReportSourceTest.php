<?php

declare(strict_types=1);

namespace Analytics\Tests\Feature\Boundary;

use Analytics\Contracts\AuthoritativeSchoolFacts;
use Analytics\Contracts\AuthoritativeSchoolFactsAuthority;
use Analytics\Infrastructure\Government\AuthoritativeSchoolFactsService;
use Analytics\Tests\Support\SyntheticAuthoritativeSchoolFactsAuthority;
use Contingent\Domain\Models\SchoolEnrollment;
use Contingent\Domain\Models\StudentEnrollment;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Testing\ServiceTestCase;
use Edufy\Tools\Testing\CanonicalReferenceDouble;
use Illuminate\Support\Str;
use InvalidArgumentException;
use OverflowException;
use SchoolOrg\Contracts\ReportingCapture;
use SchoolOrg\Domain\Models\AcademicYear;
use SchoolOrg\Domain\Models\School;
use SchoolOrg\Domain\Models\SchoolClass;

/**
 * Source Sessions v2 producer verification on guarded PG16:
 * multi-page initial pagination, in-flight PG16 mutations in (H0, H1], seal catch-up stream,
 * reconcile receipt issuance, and post-seal revocation on PG16 mutation after H1.
 */
final class GovernmentAnnualReportSourceTest extends ServiceTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->artisan('migrate:fresh')->assertSuccessful();
        CanonicalReferenceDouble::accept();
    }

    public function test_source_sessions_v2_lifecycle_catches_up_in_flight_pg16_mutations_and_revokes_receipt_after_post_seal_mutation(): void
    {
        $authority = new SyntheticAuthoritativeSchoolFactsAuthority;
        $this->app->instance(AuthoritativeSchoolFactsAuthority::class, $authority);

        $schoolB = School::factory()->create(['id' => '01920000-0000-7000-8000-0000000000b0']);
        $schoolC = School::factory()->create(['id' => '01920000-0000-7000-8000-0000000000c0']);
        $this->seedSchoolYear($schoolB->id, 2);
        $this->seedSchoolYear($schoolC->id, 3);

        $service = app(AuthoritativeSchoolFacts::class);
        $generationId = (string) Str::uuid7();
        $selection = [
            'kind' => 'annual',
            'from' => '2026-06-30',
            'to' => '2026-06-30',
            'school_id' => null,
            'form_version' => '483/2025-09-16',
            'algorithm_version' => 'oo1-483-v2',
            'min_cell' => 1,
        ];

        $opened = $service->open('government', 'open-1', $generationId, $selection);
        $sessionId = $opened['session_id'];
        $h0 = $opened['initial_cut'];
        $initialCutId = $h0['cut_id'];

        $this->assertSame('ready', $opened['status']);
        $this->assertTrue($opened['synthetic']);

        // Read page 1 of initial roster stream (schoolB), advancing cursor past 01920000-0000-7000-8000-0000000000b0.
        $rosterPage1 = $service->page('government', $sessionId, $initialCutId, 'roster', null, null, 1);
        $this->assertCount(1, $rosterPage1['rows']);
        $this->assertSame($schoolB->id, $rosterPage1['rows'][0]['school_id']);
        $this->assertTrue($rosterPage1['has_more']);
        $this->assertNotNull($rosterPage1['next_cursor']);

        // While initial pagination is in progress after H0, insert schoolA with a smaller UUID (< schoolB)
        // and add a new enrollment in schoolC.
        $schoolA = School::factory()->create(['id' => '01920000-0000-7000-8000-0000000000a0']);
        $this->seedSchoolYear($schoolA->id, 1);
        $this->addEnrollment($schoolC->id);

        // Read page 2 of initial roster stream (schoolC). Because initial snapshot was captured at H0,
        // schoolA (inserted after H0) is not in H0 and must be delivered by changes stream after seal!
        $rosterPage2 = $service->page('government', $sessionId, $initialCutId, 'roster', null, $rosterPage1['next_cursor'], 1);
        $this->assertCount(1, $rosterPage2['rows']);
        $this->assertSame($schoolC->id, $rosterPage2['rows'][0]['school_id']);
        $this->assertFalse($rosterPage2['has_more']);
        $this->assertNull($rosterPage2['next_cursor']);

        // Close all 3 schools at the current capture cut before sealing.
        $cutBeforeSeal = app(ReportingCapture::class)->capture();
        foreach ([$schoolA->id, $schoolB->id, $schoolC->id] as $id) {
            $authority->setSchoolOpeningBaseline($id, '2025-09-01');
            $authority->closeAllAnnualPeriods($id, '2026-06-30', $cutBeforeSeal);
        }

        // Seal session at H1.
        $sealed = $service->seal('government', $sessionId, 'seal-1');
        $this->assertSame('sealed', $sealed['status']);
        $this->assertSame($h0['epoch'], $sealed['final_cut']['epoch']);
        $this->assertGreaterThan((int) $h0['cursor'], (int) $sealed['final_cut']['cursor']);
        $finalCutId = $sealed['final_cut']['cut_id'];

        // Drain changes stream in (H0, H1]: must contain schoolA and schoolC!
        $changesAffectedSchools = [];
        $cursor = null;
        do {
            $changesPage = $service->page('government', $sessionId, $finalCutId, 'changes', null, $cursor, 2);
            foreach ($changesPage['rows'] as $row) {
                foreach ($row['affected_school_ids'] as $affectedId) {
                    $changesAffectedSchools[] = $affectedId;
                }
            }
            $cursor = $changesPage['next_cursor'];
        } while ($changesPage['has_more']);

        $this->assertContains($schoolA->id, $changesAffectedSchools);
        $this->assertContains($schoolC->id, $changesAffectedSchools);

        // Reconcile at H1 succeeds when consumer digests and counts match the sealed final cut.
        $reconciled = $service->reconcile(
            'government',
            $sessionId,
            $finalCutId,
            $sealed['roster_digest'],
            $sealed['aggregate_digest'],
            $sealed['coverage_digest'],
            $sealed['counts'],
        );
        $this->assertSame('match', $reconciled['verdict']);
        $this->assertSame('valid', $reconciled['receipt_status']);
        $this->assertNotNull($reconciled['receipt']);

        // Mutating PG16 after H1 automatically revokes the reconciled producer receipt!
        $this->addEnrollment($schoolB->id);
        $statusAfterMutation = $service->status('government', $sessionId);
        $this->assertSame('revoked', $statusAfterMutation['status']);
        $this->assertSame('revoked', $statusAfterMutation['receipt_status']);
        $this->assertSame('post_seal_capture_mutation', $statusAfterMutation['last_error']);

        // Release is idempotent.
        $released1 = $service->release('government', $sessionId, 'rel-1', $reconciled['receipt']['receipt_digest']);
        $released2 = $service->release('government', $sessionId, 'rel-1', $reconciled['receipt']['receipt_digest']);
        $this->assertSame('released', $released1['status']);
        $this->assertSame($released1, $released2);
    }

    public function test_source_sessions_v2_rejects_invalid_cursor_scope_unsealed_changes_and_oversized_limits(): void
    {
        $authority = new SyntheticAuthoritativeSchoolFactsAuthority;
        $this->app->instance(AuthoritativeSchoolFactsAuthority::class, $authority);

        $schoolA = School::factory()->create(['id' => '01920000-0000-7000-8000-0000000000d1']);
        $schoolB = School::factory()->create(['id' => '01920000-0000-7000-8000-0000000000d2']);
        $this->seedSchoolYear($schoolA->id, 1);
        $this->seedSchoolYear($schoolB->id, 1);

        /** @var AuthoritativeSchoolFactsService $service */
        $service = app(AuthoritativeSchoolFacts::class);
        $selection = [
            'kind' => 'annual',
            'from' => '2026-06-30',
            'to' => '2026-06-30',
            'school_id' => null,
            'form_version' => '483/2025-09-16',
            'algorithm_version' => 'oo1-483-v2',
            'min_cell' => 1,
        ];
        $open1 = $service->open('government', 'open-s1', (string) Str::uuid7(), $selection);
        $open2 = $service->open('government', 'open-s2', (string) Str::uuid7(), $selection);
        $s1 = $open1['session_id'];
        $c1 = $open1['initial_cut']['cut_id'];
        $s2 = $open2['session_id'];
        $c2 = $open2['initial_cut']['cut_id'];

        try {
            $service->page('government', $s1, $c1, 'changes', null, null, 10);
            $this->fail('Changes stream before seal must fail.');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('sealed final cut', $e->getMessage());
        }

        try {
            $service->page('government', $s1, $c1, 'roster', null, null, 129);
            $this->fail('Page limit > 128 must fail.');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('page_limit_exceeded', $e->getMessage());
        }

        $page1 = $service->page('government', $s1, $c1, 'roster', null, null, 1);
        $this->assertNotNull($page1['next_cursor']);

        try {
            $service->page('government', $s2, $c2, 'roster', null, $page1['next_cursor'], 1);
            $this->fail('Cursor from another session must be rejected.');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('cursor_scope_mismatch', $e->getMessage());
        }

        $service->maxRowBytes = 32;
        try {
            $service->page('government', $s2, $c2, 'roster', null, null, 1);
            $this->fail('Oversized row must fail closed with row_too_large.');
        } catch (OverflowException $e) {
            $this->assertStringContainsString('row_too_large', $e->getMessage());
        }
    }

    private function seedSchoolYear(string $schoolId, int $studentsCount): void
    {
        app(TenantContext::class)->runFor(new TenantKey('school', $schoolId), function () use ($schoolId, $studentsCount): void {
            $year = AcademicYear::factory()->create([
                'school_id' => $schoolId,
                'name' => '2025/2026',
                'starts_on' => '2025-09-01',
                'ends_on' => '2026-08-31',
            ]);
            $class = SchoolClass::factory()->create([
                'school_id' => $schoolId,
                'academic_year_id' => $year->id,
                'grade' => 5,
            ]);
            for ($i = 0; $i < $studentsCount; $i++) {
                $enrollment = SchoolEnrollment::factory()->create([
                    'school_id' => $schoolId,
                    'enrolled_at' => '2025-09-01',
                    'status' => 'active',
                ]);
                StudentEnrollment::factory()->create([
                    'school_id' => $schoolId,
                    'student_id' => $enrollment->student_id,
                    'class_id' => $class->id,
                    'enrolled_at' => '2025-09-01',
                    'is_active' => true,
                ]);
            }
        });
    }

    private function addEnrollment(string $schoolId): void
    {
        app(TenantContext::class)->runFor(new TenantKey('school', $schoolId), function () use ($schoolId): void {
            $class = SchoolClass::query()->where('school_id', $schoolId)->firstOrFail();
            $enrollment = SchoolEnrollment::factory()->create([
                'school_id' => $schoolId,
                'enrolled_at' => '2025-10-01',
                'status' => 'active',
            ]);
            StudentEnrollment::factory()->create([
                'school_id' => $schoolId,
                'student_id' => $enrollment->student_id,
                'class_id' => $class->id,
                'enrolled_at' => '2025-10-01',
                'is_active' => true,
            ]);
        });
    }
}
