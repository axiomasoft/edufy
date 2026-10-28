<?php

declare(strict_types=1);

namespace Moderation\Tests\Feature\Contours;

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Testing\CommittedDatabase;
use Edufy\Testing\ServiceTestCase;
use Illuminate\Log\Logger;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Mockery;
use Monolog\Handler\TestHandler;
use Monolog\Logger as MonologLogger;
use Monolog\LogRecord;
use Moderation\Application\Crisis\ManualCrisisEscalation;
use Moderation\Application\Ports\Ai\AgentRunHandle;
use Moderation\Application\Ports\Ai\AgentRunner;
use Moderation\Application\Ports\Ai\AgentTaskReader;
use Moderation\Application\Ports\Ai\CrisisDetectionParser;
use Moderation\Application\Ports\Ai\CrisisDetectionResult;
use Moderation\Application\Ports\Ai\CrisisReportData;
use Moderation\Application\Ports\Ai\CrisisReporter;
use Moderation\Application\Prescreen\PrescreenAdapter;
use Moderation\Application\Prescreen\PrescreenVerdictExtractor;
use Moderation\Domain\Models\Report;
use Throwable;

/**
 * P5.5 crisis contour: the content of a crisis (message body, AI excerpt, report comment) never reaches a log record,
 * an alert/outbox payload or an exception text. The log is captured on a real Monolog handler of the testing channel.
 * The AI owner stays unavailable (AiCrisisReporter), so every path below is the real refusal, not a mock.
 */
final class CrisisSignalContourTest extends ServiceTestCase
{
    use CommittedDatabase;

    private const BODY = 'CRISIS-BODY-7f3a private message text';

    private const EXCERPT = 'CRISIS-EXCERPT-91bc private AI excerpt';

    private const COMMENT = 'CRISIS-COMMENT-4de2 private report comment';

    private TestHandler $logs;

    protected function setUp(): void
    {
        parent::setUp();
        $this->logs = new TestHandler;
        Log::swap(new Logger(new MonologLogger('testing', [$this->logs]), $this->app['events']));
    }

    public function test_the_log_detector_sees_content_so_a_clean_run_is_a_real_proof(): void
    {
        Log::warning('canary', ['message' => self::BODY]);

        self::assertStringContainsString(self::BODY, $this->logDump());
    }

    public function test_failed_prescreen_fork_keeps_content_out_of_logs_alert_and_exception_text(): void
    {
        $this->bindDetection();
        $school = (string) Str::uuid7();

        $screen = app(TenantContext::class)->runFor(new TenantKey('school', $school), fn (): array => app(PrescreenAdapter::class)->screen([
            'school_id' => $school, 'student_id' => (string) Str::uuid7(), 'body' => self::BODY,
            'age_band' => 'child', 'surface' => 'school_messenger', 'subject_type' => 'msg_messages', 'content_ref' => 'message-ref',
        ]));

        self::assertSame('published', $screen['state']);
        $alert = DB::table('carrier_outbox')->where('name', 'moderation.crisis.fork_failed')->sole();
        $payload = json_decode($alert->payload, true, flags: JSON_THROW_ON_ERROR);
        self::assertEqualsCanonicalizing(['school_id', 'prescreen_task_id', 'surface'], array_keys($payload));
        self::assertTrue($this->logs->hasWarningThatContains('moderation.crisis_fork_failed'));
        self::assertStringContainsString('moderation.ai.crisis_reporter.report', $this->logDump());
        // published_body is the delivered message itself (the main verdict), not a crisis side channel.
        $this->assertNoContent($this->logDump().$alert->payload);
    }

    public function test_fork_without_a_student_subject_refuses_with_a_text_free_of_content(): void
    {
        $this->bindDetection();
        $school = (string) Str::uuid7();

        app(TenantContext::class)->runFor(new TenantKey('school', $school), fn () => app(PrescreenAdapter::class)->screen([
            'school_id' => $school, 'body' => self::BODY, 'age_band' => 'child', 'surface' => 'school_messenger',
            'subject_type' => 'msg_messages', 'content_ref' => 'message-ref',
        ]));

        self::assertSame(1, DB::table('carrier_outbox')->where('name', 'moderation.crisis.fork_failed')->count());
        self::assertStringContainsString('Crisis fork requires school_id and student_id.', $this->logDump());
        $this->assertNoContent($this->logDump().DB::table('carrier_outbox')->where('name', 'moderation.crisis.fork_failed')->sole()->payload);
    }

    public function test_the_closed_reporter_refuses_before_io_with_a_text_free_of_content(): void
    {
        $data = new CrisisReportData(studentId: (string) Str::uuid7(), schoolId: (string) Str::uuid7(), triggerSource: 'prescreen_fork',
            category: 'danger', actionTaken: 'notify_staff', transcriptFragment: self::EXCERPT, sourceRef: 'message-ref');
        $caught = null;
        try {
            app(CrisisReporter::class)->report($data);
        } catch (Throwable $error) {
            $caught = $error;
        }

        self::assertInstanceOf(CapabilityUnavailable::class, $caught);
        $this->assertNoContent($caught->getMessage().$caught->getTraceAsString());
    }

    public function test_manual_danger_signal_commits_without_the_report_comment_in_outbox_or_logs(): void
    {
        $school = (string) Str::uuid7();
        $report = app(TenantContext::class)->runFor(new TenantKey('school', $school), function () use ($school): Report {
            $report = Report::factory()->create(['school_id' => $school, 'reason' => 'danger', 'reportable_id' => null,
                'reportable_ref' => 'private-content', 'comment' => self::COMMENT]);
            app(ManualCrisisEscalation::class)->fromDangerReport($report, null, self::COMMENT);

            return $report;
        });

        $rows = DB::table('carrier_outbox')->where('name', 'moderation.crisis.manual_required')->get();
        self::assertCount(1, $rows);
        self::assertSame(['report_id' => $report->id, 'trigger_source' => 'manual_report_danger'],
            json_decode($rows[0]->payload, true, flags: JSON_THROW_ON_ERROR));
        $this->assertNoContent($rows[0]->payload.$this->logDump());
        $this->assertNoContent(json_encode(DB::table('carrier_outbox')->get()->all(), JSON_THROW_ON_ERROR));
    }

    private function assertNoContent(string $haystack): void
    {
        foreach ([self::BODY, self::EXCERPT, self::COMMENT, 'CRISIS-BODY', 'CRISIS-EXCERPT', 'CRISIS-COMMENT'] as $content) {
            self::assertStringNotContainsString($content, $haystack);
        }
    }

    private function logDump(): string
    {
        return json_encode(array_map(fn (LogRecord $record): array => [$record->message, $record->context], $this->logs->getRecords()), JSON_THROW_ON_ERROR);
    }

    /** The AI runner/reader/parser report a crisis with an excerpt; the real closed reporter then refuses the hand-off. */
    private function bindDetection(): void
    {
        $entitlement = Mockery::mock(\Moderation\Application\Ports\Commerce\EntitlementPort::class);
        $entitlement->shouldReceive('isAgentEnabled')->andReturn(true);
        $this->app->instance(\Moderation\Application\Ports\Commerce\EntitlementPort::class, $entitlement);
        $runner = Mockery::mock(AgentRunner::class);
        $runner->shouldReceive('run')->andReturnUsing(function (object $request): AgentRunHandle {
            $id = (string) Str::uuid7();
            if ($request->agentCode === 'moderation') {
                app(PrescreenVerdictExtractor::class)->remember($id, ['verdict' => 'allow', 'labels' => ['crisis_risk'],
                    'reasons' => ['Policy'], 'case_id' => 'case-1']);
            }

            return new AgentRunHandle($id, 'completed');
        });
        $this->app->instance(AgentRunner::class, $runner);
        $tasks = Mockery::mock(AgentTaskReader::class);
        $tasks->shouldReceive('output')->andReturn(['detected' => true]);
        $this->app->instance(AgentTaskReader::class, $tasks);
        $parser = Mockery::mock(CrisisDetectionParser::class);
        $parser->shouldReceive('parse')->andReturn(new CrisisDetectionResult(true, 'danger', 0.9, self::EXCERPT));
        $this->app->instance(CrisisDetectionParser::class, $parser);
    }
}
