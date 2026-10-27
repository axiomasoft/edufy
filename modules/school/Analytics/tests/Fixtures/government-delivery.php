<?php

declare(strict_types=1);

use Analytics\Contracts\GovernmentSchoolFactsFeed;
use Analytics\Contracts\SchoolFactsPublication;
use Analytics\Domain\Models\SchoolAnalyticsDaily;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Outbox\Relay;
use Edufy\Tools\Testing\OwnerApplications;
use Illuminate\Support\Facades\DB;
use SchoolOrg\Contracts\SchoolMinistryDenormWriter;
use SchoolOrg\Domain\Models\School;
use SchoolOrg\Infrastructure\Messaging\JurisdictionChangedConsumer;
use SchoolOrg\Infrastructure\SchoolMinistryDenormEloquentWriter;

require dirname(__DIR__, 5).'/tools/testing/OwnerApplications.php';
OwnerApplications::boot('school');
$input = json_decode($argv[1], true, flags: JSON_THROW_ON_ERROR);
$school = $input['school'];
$result = ['login' => DB::selectOne('SELECT session_user AS login')->login];
if ($input['operation'] === 'publish') {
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
