<?php

declare(strict_types=1);

namespace Moderation\Tests\Feature;

use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Moderation\Application\Crisis\ManualCrisisEscalation;
use Moderation\Application\Ports\Platform\AuditReadFeed;
use Moderation\Application\Processes\ComplaintProcess;
use Moderation\Domain\Enums\ReportStatus;
use Moderation\Domain\Models\ManualCrisisSignal;
use Moderation\Domain\Models\Report;
use Moderation\Tests\Support\ModerationTestSupport;
use Tests\TestCase;

/**
 * the mandatory crisis path works with the optional AI owner unavailable (AiCrisisReporter; AI owner integration pending) and
 * commerce entitlement off. A danger report is accepted, stays in the human FSM queue, its complaint fact reaches the
 * outbox for the Notifications audience and the missed AI hand-off is audited.
 */
final class CrisisWithoutAiTest extends TestCase
{
    use ModerationTestSupport, RefreshDatabase;

    public function test_danger_report_stays_on_the_human_path_with_audit_when_ai_and_commerce_are_off(): void
    {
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
            self::assertSame([['report_id' => $reportId, 'trigger_source' => 'manual_report_danger']], $this->outbox('moderation.crisis.manual_required'));
            $audit = app(AuditReadFeed::class)->forAction('moderation.crisis.manual_without_ai');
            self::assertCount(1, $audit);
            self::assertSame($reportId, $audit[0]['record']->objectId);
            self::assertSame(['trigger_source' => 'manual_report_danger'], $audit[0]['record']->payload);

            app(ComplaintProcess::class)->fire('sanctions.take_in_review', $reportId, [], $admin);
            self::assertSame(ReportStatus::InReview, Report::query()->findOrFail($reportId)->status);
            app(ManualCrisisEscalation::class)->fromDangerReport(Report::query()->findOrFail($reportId), $teacher);
            self::assertCount(1, $this->outbox('moderation.crisis.manual_required'));
            self::assertSame(1, ManualCrisisSignal::query()->where('mod_manual_crisis_signals.school_id', $school)->count());
        });
    }

    public function test_missing_student_does_not_suppress_the_human_signal(): void
    {
        $this->scriptOwners();
        $school = $this->uuid();
        $this->inSchool($school, function () use ($school): void {
            $report = Report::factory()->create(['school_id' => $school, 'reason' => 'danger', 'reportable_id' => null, 'reportable_ref' => 'private-content']);
            app(ManualCrisisEscalation::class)->fromDangerReport($report, null);
            self::assertSame([['report_id' => $report->id, 'trigger_source' => 'manual_report_danger']], $this->outbox('moderation.crisis.manual_required'));
            self::assertSame(1, ManualCrisisSignal::query()->where('mod_manual_crisis_signals.school_id', $school)->count());
        });
    }

    public function test_human_queue_and_signal_roll_back_together_if_the_outbox_cannot_persist(): void
    {
        $this->scriptOwners();
        $school = $this->uuid();
        $actor = $this->uuid();
        $teacher = $this->uuid();
        $this->school->addStaff($school, $teacher)->addReviewer($school, $actor);
        $this->policy('school', $school);
        DB::statement("ALTER TABLE carrier_outbox ADD CONSTRAINT manual_signal_failure CHECK (name <> 'moderation.crisis.manual_required')");
        try {
            $this->inSchool($school, fn () => app(ComplaintProcess::class)->report([
                'school_id' => $school, 'reportable_type' => 'users', 'reportable_id' => $teacher, 'reason' => 'danger',
            ], $actor));
            self::fail('Required outbox failure was swallowed.');
        } catch (QueryException) {
        } finally {
            DB::statement('ALTER TABLE carrier_outbox DROP CONSTRAINT manual_signal_failure');
        }
        $this->inSchool($school, function () use ($school): void {
            self::assertSame(0, Report::query()->where('mod_reports.school_id', $school)->count());
            self::assertSame(0, ManualCrisisSignal::query()->where('mod_manual_crisis_signals.school_id', $school)->count());
            self::assertSame([], $this->outbox('moderation.crisis.manual_required'));
        });
    }
}
