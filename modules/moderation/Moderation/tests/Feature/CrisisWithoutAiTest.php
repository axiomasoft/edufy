<?php

declare(strict_types=1);

namespace Moderation\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Moderation\Application\Ports\Platform\AuditReadFeed;
use Moderation\Application\Processes\ComplaintProcess;
use Moderation\Domain\Enums\ReportStatus;
use Moderation\Domain\Models\Report;
use Moderation\Tests\Support\ModerationTestSupport;
use Tests\TestCase;

/**
 * C5.1 §4: the mandatory crisis path works with the optional AI owner unavailable (AiCrisisReporter, pending:C4.2) and
 * commerce entitlement off. A danger report is accepted, stays in the human FSM queue, its complaint fact reaches the
 * outbox for the Notifications audience and the missed AI hand-off is audited.
 */
final class CrisisWithoutAiTest extends TestCase
{
    use ModerationTestSupport, RefreshDatabase;

    public function test_danger_report_stays_on_the_human_path_with_audit_when_ai_and_commerce_are_off(): void
    {
        $this->installCanonicalReferenceStub();
        $this->scriptOwners();
        $school = $this->uuid();
        $teacher = $this->uuid();
        $admin = $this->uuid();
        $this->school->addStaff($school, $teacher)->addReviewer($school, $admin);
        $this->policy('school', $school);

        $this->inSchool($school, function () use ($admin, $school, $teacher): void {
            $reportId = app(ComplaintProcess::class)->report([
                'school_id' => $school,
                'reportable_type' => 'users',
                'reportable_id' => $teacher,
                'reason' => 'danger',
            ], $admin);

            self::assertSame(ReportStatus::Open, Report::query()->findOrFail($reportId)->status);
            self::assertCount(1, $this->outbox('moderation.complaint.reported'));
            $audit = app(AuditReadFeed::class)->forAction('moderation.crisis.manual_without_ai');
            self::assertCount(1, $audit);
            self::assertSame($reportId, $audit[0]['record']->objectId);
            self::assertSame(['trigger_source' => 'manual_report_danger'], $audit[0]['record']->payload);

            app(ComplaintProcess::class)->fire('sanctions.take_in_review', $reportId, [], $admin);
            self::assertSame(ReportStatus::InReview, Report::query()->findOrFail($reportId)->status);
        });
    }
}
