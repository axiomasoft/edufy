<?php

declare(strict_types=1);

use Analytics\Contracts\GovernmentSchoolFactsFeed;
use Analytics\Contracts\SchoolFactsPublication;
use Analytics\Domain\Models\SchoolAnalyticsDaily;
use Contingent\Domain\Models\EducationDocument;
use Contingent\Domain\Models\SchoolEnrollment;
use Contingent\Domain\Models\SchoolStaff;
use Contingent\Domain\Models\StudentEnrollment;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Outbox\Relay;
use Edufy\Tools\Testing\OwnerApplications;
use Illuminate\Support\Facades\DB;
use SchoolOrg\Contracts\SchoolMinistryDenormWriter;
use SchoolOrg\Domain\Models\AcademicYear;
use SchoolOrg\Domain\Models\School;
use SchoolOrg\Domain\Models\SchoolClass;
use SchoolOrg\Infrastructure\Messaging\JurisdictionChangedConsumer;
use SchoolOrg\Infrastructure\SchoolMinistryDenormEloquentWriter;

require dirname(__DIR__, 5).'/tools/testing/OwnerApplications.php';
OwnerApplications::boot('school');
$input = json_decode($argv[1], true, flags: JSON_THROW_ON_ERROR);
$school = $input['school'];
$result = ['login' => DB::selectOne('SELECT session_user AS login')->login];
if ($input['operation'] === 'create') {
    School::factory()->create(['id' => $school]);
} elseif ($input['operation'] === 'history') {
    app(TenantContext::class)->runFor(new TenantKey('school', $school), function () use ($school, &$result): void {
        [$student, $staff] = json_decode((string) getenv('EDUFY_TEST_CANONICAL_ACCOUNTS'), true, flags: JSON_THROW_ON_ERROR);
        $year = AcademicYear::factory()->create(['school_id' => $school, 'name' => '2024/2025',
            'starts_on' => '2024-09-01', 'ends_on' => '2025-08-31', 'is_current' => false]);
        AcademicYear::factory()->create(['school_id' => $school, 'is_current' => true]);
        $class = SchoolClass::factory()->create(['school_id' => $school, 'academic_year_id' => $year->id,
            'grade' => 5, 'is_active' => false]);
        $enrollment = SchoolEnrollment::factory()->create(['school_id' => $school, 'student_id' => $student, 'enrolled_at' => '2024-09-01',
            'left_at' => '2024-10-12', 'status' => 'left', 'exit_basis' => 'transfer']);
        StudentEnrollment::factory()->create(['school_id' => $school, 'student_id' => $enrollment->student_id,
            'class_id' => $class->id, 'enrolled_at' => '2024-09-01', 'left_at' => '2024-10-12', 'is_active' => false]);
        SchoolStaff::factory()->create(['school_id' => $school, 'user_id' => $staff, 'hired_at' => '2024-09-01', 'fired_at' => '2024-10-12',
            'is_active' => false, 'qualification_category' => 'highest', 'category_assigned_on' => '2024-10-11', 'education_level' => 'higher_pedagogical']);
        SchoolStaff::factory()->create(['school_id' => $school, 'user_id' => $student, 'hired_at' => null]);
        EducationDocument::factory()->create(['school_id' => $school, 'student_id' => $enrollment->student_id,
            'academic_year_id' => $year->id, 'issued_by' => $staff, 'issued_on' => '2024-10-10', 'doc_kind' => 'certificate', 'with_honors' => true]);
        SchoolAnalyticsDaily::query()->create(['school_id' => $school, 'date' => '2024-10-10',
            'attendance_rate' => '0.9000', 'avg_mark' => '4.00', 'at_risk_students_count' => 0,
            'open_moderation_reports_count' => 0, 'ai_credits_burn_rate_pct' => null, 'enrollment_requests_pending_count' => 0]);
        $feed = app(GovernmentSchoolFactsFeed::class);
        $result['year'] = $year->id;
        $result['class'] = $class->id;
        $result['forms'] = [
            'daily_dashboard' => $feed->daily($school, '2024-10-10', 5),
            'academic_year' => $feed->academicYear($school, '2024-10-10'),
            'contingent_counts' => $feed->contingent($school, '2024-10-10', '2024-09-01'),
            'report_counts' => $feed->report($school, $year->id, '2024-10-10', '2024-09-01'),
        ];
    });
} elseif ($input['operation'] === 'correct-year') {
    app(TenantContext::class)->runFor(new TenantKey('school', $school),
        fn () => AcademicYear::query()->where('school_id', $school)->where('id', $input['year'])->update(['name' => '2024/2025 corrected']));
} elseif ($input['operation'] === 'publish') {
    app(TenantContext::class)->runFor(new TenantKey('school', $school), function () use ($input, $school, &$result): void {
        School::factory()->create(['id' => $school]);
        DB::transaction(function () use ($input, $school, &$result): void {
            SchoolAnalyticsDaily::query()->create(['school_id' => $school, 'date' => $input['day'],
                'attendance_rate' => null, 'avg_mark' => null, 'at_risk_students_count' => 0,
                'open_moderation_reports_count' => 0, 'ai_credits_burn_rate_pct' => null, 'enrollment_requests_pending_count' => 0]);
            $result['envelope'] = app(GovernmentSchoolFactsFeed::class)->daily($school, $input['day'], 5);
            app(SchoolFactsPublication::class)->publish($result['envelope']);
        });
    });
    $result['event_id'] = DB::table('carrier_outbox')->where('name', 'analytics.school_facts.published')->sole()->id;
    $result['published'] = app(Relay::class)->publishPending();
} elseif ($input['operation'] === 'consume') {
    if ($input['fail'] ?? false) {
        app()->bind(SchoolMinistryDenormWriter::class, fn () => new class implements SchoolMinistryDenormWriter
        {
            public function applyJurisdiction(string $schoolId, string $ministryId, int $revision): bool
            {
                (new SchoolMinistryDenormEloquentWriter)->applyJurisdiction($schoolId, $ministryId, $revision);
                throw new RuntimeException('Injected failure after the projection write.');
            }
        });
    }
    $result['consumed'] = app(Relay::class)->consumeLocal(JurisdictionChangedConsumer::CONSUMER_KEY);
    $result['projection'] = app(TenantContext::class)->runFor(new TenantKey('school', $school),
        fn () => School::query()->findOrFail($school)->only(['ministry_id', 'ministry_revision']));
    $result['receipts'] = DB::table('carrier_inbox')->where('consumer_key', JurisdictionChangedConsumer::CONSUMER_KEY)->count();
} else {
    throw new InvalidArgumentException('Unknown delivery fixture operation.');
}
echo json_encode($result, JSON_THROW_ON_ERROR);
