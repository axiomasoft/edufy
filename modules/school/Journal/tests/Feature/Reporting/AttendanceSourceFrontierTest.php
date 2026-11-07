<?php

declare(strict_types=1);

namespace Journal\Tests\Feature\Reporting;

use Contingent\Domain\Models\SchoolEnrollment;
use Contingent\Domain\Models\StudentEnrollment;
use Edufy\Testing\CommittedDatabase;
use Edufy\Testing\ServiceTestCase;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Journal\Domain\Models\ClassSession;
use Journal\Infrastructure\Reporting\JournalAttendanceMaterializationClosureEloquentReader;
use Journal\Tests\Support\SessionAdmissionFixture;
use Journal\Tests\Support\SessionInventoryWorld;
use SchoolOrg\Contracts\AttendanceGroupMembershipReadAdmission;
use SchoolOrg\Contracts\AttendanceMaterializationClosureUnavailable;
use SchoolOrg\Contracts\AttendanceRosterReadAdmission;
use SchoolOrg\Contracts\AttendanceSessionReadAdmission;
use SchoolOrg\Contracts\AttendanceSourceFrontierContract;
use SchoolOrg\Contracts\ClassTermContext;
use SchoolOrg\Contracts\ContingentAttendanceSourceFrontierReader;
use SchoolOrg\Contracts\JournalAttendanceMaterializationClosureReader;
use SchoolOrg\Contracts\ReportingCapture;
use SchoolOrg\Contracts\SchoolOrgAttendanceSourceFrontierReader;
use SchoolOrg\Tests\Support\SyntheticAttendanceSourceFrontierWitness;

final class AttendanceSourceFrontierTest extends ServiceTestCase
{
    use CommittedDatabase;

    private const ACTOR = '019a0000-0000-7000-8000-000000000099';

    private SessionInventoryWorld $world;

    private SessionAdmissionFixture $sessionAdmission;

    protected function setUp(): void
    {
        parent::setUp();
        $this->world = SessionInventoryWorld::create();
        $this->sessionAdmission = new SessionAdmissionFixture;
        app()->instance(AttendanceSessionReadAdmission::class, $this->sessionAdmission);
        app()->instance(AttendanceRosterReadAdmission::class, new class implements AttendanceRosterReadAdmission
        {
            public function assertCurrent(string $actorId, ClassTermContext $context): void {}
        });
        app()->instance(AttendanceGroupMembershipReadAdmission::class, new class implements AttendanceGroupMembershipReadAdmission
        {
            public function assertCurrent(string $actorId, ClassTermContext $context): void {}
        });
    }

    public function test_default_production_binding_returns_partial_observation_and_fails_closed_when_qualified(): void
    {
        self::assertInstanceOf(
            JournalAttendanceMaterializationClosureEloquentReader::class,
            app(JournalAttendanceMaterializationClosureReader::class),
        );
        $this->world->session(values: ['status' => 'held']);

        $observed = $this->world->tenant(fn () => app(JournalAttendanceMaterializationClosureReader::class)->observe($this->world->context, self::ACTOR));
        self::assertFalse($observed->isClosed());
        self::assertSame('partial', $observed->completeness);
        self::assertNull($observed->checkpoint);
        self::assertSame('historical_calendar_and_session_inventory_closure_missing', $observed->missingInput);
        self::assertContains('timetable_materialization_and_journal_closure_missing', $observed->gaps);

        $this->expectException(AttendanceMaterializationClosureUnavailable::class);
        $this->expectExceptionMessage('verified_historical_baseline_and_source_frontier_contract_unavailable');
        $this->world->tenant(fn () => app(JournalAttendanceMaterializationClosureReader::class)->readQualified($this->world->context, self::ACTOR));
    }

    public function test_default_session_admission_denies_before_sensitive_sql(): void
    {
        app()->forgetInstance(AttendanceSessionReadAdmission::class);
        $sensitive = [];
        DB::listen(function (QueryExecuted $query) use (&$sensitive): void {
            if (str_contains($query->sql, 'jrn_class_sessions') || str_contains($query->sql, 'jrn_attendance') || str_contains($query->sql, 'sch_timetable_entries')) {
                $sensitive[] = $query->sql;
            }
        });

        try {
            $this->world->tenant(fn () => app(JournalAttendanceMaterializationClosureReader::class)->observe($this->world->context, self::ACTOR));
            self::fail('Expected session admission denial.');
        } catch (AttendanceMaterializationClosureUnavailable $error) {
            self::assertSame('report_session_read_admission_unavailable', $error->getMessage());
            self::assertSame([], $sensitive);
        }
    }

    public function test_unified_capture_cut_coordinates_contingent_schoolorg_and_journal_frontiers_and_detects_post_cut_mutations(): void
    {
        $student = (string) Str::uuid();
        $this->world->tenant(function () use ($student): void {
            SchoolEnrollment::factory()->create([
                'school_id' => $this->world->context->selection->schoolId,
                'student_id' => $student,
                'enrolled_at' => '2025-08-01',
                'left_at' => null,
                'status' => 'active',
            ]);
            StudentEnrollment::factory()->create([
                'school_id' => $this->world->context->selection->schoolId,
                'class_id' => $this->world->context->selection->classId,
                'student_id' => $student,
                'enrolled_at' => '2025-09-01',
                'left_at' => null,
                'is_active' => true,
            ]);
        });
        $session = $this->world->session(values: ['date' => '2025-09-05', 'status' => 'held']);

        $cut = $this->world->tenant(fn () => app(ReportingCapture::class)->capture());
        $witness = SyntheticAttendanceSourceFrontierWitness::forCut($cut, $this->world->context);
        app()->instance(AttendanceSourceFrontierContract::class, $witness);

        $schoolOrgFrontier = $this->world->tenant(fn () => app(SchoolOrgAttendanceSourceFrontierReader::class)->readQualified($this->world->context, self::ACTOR));
        $contingentFrontier = $this->world->tenant(fn () => app(ContingentAttendanceSourceFrontierReader::class)->readQualified($this->world->context, self::ACTOR));
        $closure = $this->world->tenant(fn () => app(JournalAttendanceMaterializationClosureReader::class)->readQualified($this->world->context, self::ACTOR));

        self::assertTrue($schoolOrgFrontier->isComplete());
        self::assertTrue($contingentFrontier->isComplete());
        self::assertTrue($closure->isClosed());

        $contextSource = $closure->reportContextSource($schoolOrgFrontier);
        self::assertSame('complete', $contextSource['completeness']);
        self::assertSame('current', $contextSource['validity']);

        // Mutating a Journal session invalidates the pinned session inventory revision and marks closure stale on re-observation.
        $witness->expectedSessionInventoryRevision = $closure->sessionInventoryRevision;
        $this->world->tenant(fn () => ClassSession::withoutTimestamps(fn () => ClassSession::query()->whereKey($session->id)->update(['status' => 'cancelled'])));
        $staleClosure = $this->world->tenant(fn () => app(JournalAttendanceMaterializationClosureReader::class)->observe($this->world->context, self::ACTOR));
        self::assertFalse($staleClosure->isClosed());
        self::assertSame('stale', $staleClosure->validity);
        self::assertContains('materialization_closure_session_revision_drift', $staleClosure->gaps);
    }
}
