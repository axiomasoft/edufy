<?php

declare(strict_types=1);

namespace Moderation\Tests\Feature;

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Testing\CommittedDatabase;
use Edufy\Testing\ServiceTestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use LogicException;
use Mockery;
use Moderation\Application\Ports\Ai\AgentRunHandle;
use Moderation\Application\Ports\Ai\AgentRunner;
use Moderation\Application\Ports\Ai\AgentRunRequest;
use Moderation\Application\Ports\Ai\AgentTaskReader;
use Moderation\Application\Ports\Ai\CrisisDetectionParser;
use Moderation\Application\Ports\Ai\CrisisDetectionResult;
use Moderation\Application\Ports\Ai\CrisisReportData;
use Moderation\Application\Ports\Ai\CrisisReporter;
use Moderation\Application\Ports\Commerce\EntitlementPort;
use Moderation\Application\Prescreen\PrescreenAdapter;
use Moderation\Application\Prescreen\PrescreenVerdictExtractor;
use PHPUnit\Framework\Attributes\DataProvider;

/** Local adapter predicates with named AI facts; the frozen wire has no student context (Q08). */
final class NativeRootCrisisPredicatesTest extends ServiceTestCase
{
    use CommittedDatabase;

    /** @return array<string, array{string, string}> */
    public static function verdicts(): array
    {
        return ['allow' => ['allow', 'published'], 'hold' => ['hold', 'held'], 'reject' => ['reject', 'rejected']];
    }

    #[DataProvider('verdicts')]
    public function test_risky_verdict_reports_once_without_changing_the_main_state(string $verdict, string $state): void
    {
        $this->bindFacts($verdict);
        $reporter = Mockery::mock(CrisisReporter::class);
        $reporter->shouldReceive('report')->once()->withArgs(function (CrisisReportData $data): bool {
            self::assertSame(0, DB::transactionLevel());
            self::assertSame('prescreen_fork', $data->triggerSource);
            self::assertSame('chatom_message', $data->sourceType);
            self::assertSame('message-ref', $data->sourceRef);

            return true;
        })->andReturn((string) Str::uuid7());
        $this->app->instance(CrisisReporter::class, $reporter);

        self::assertSame($state, $this->screen()['state']);
        self::assertSame(0, DB::table('carrier_outbox')->where('name', 'moderation.crisis.fork_failed')->count());
    }

    /** @return array<string, array{array<string, mixed>, string}> */
    public static function factualSources(): array
    {
        return [
            'message' => [[], 'chatom_message'],
            'held message' => [['subject_type' => 'msg_held_messages'], 'msg_held_message'],
            'post' => [['surface' => 'class_community', 'subject_type' => 'soc_posts', 'content_ref' => 'post-ref-42'], 'sockit_post'],
        ];
    }

    /** @param array<string, mixed> $changes */
    #[DataProvider('factualSources')]
    public function test_local_source_resolution_preserves_factual_type_and_reference(array $changes, string $source): void
    {
        $this->bindFacts('allow');
        $reporter = Mockery::mock(CrisisReporter::class);
        $reporter->shouldReceive('report')->once()->withArgs(function (CrisisReportData $data) use ($changes, $source): bool {
            self::assertSame($source, $data->sourceType);
            self::assertSame($changes['content_ref'] ?? 'message-ref', $data->sourceRef);

            return true;
        })->andReturn((string) Str::uuid7());
        $this->app->instance(CrisisReporter::class, $reporter);

        self::assertSame('published', $this->screen($changes)['state']);
    }

    #[DataProvider('verdicts')]
    public function test_failed_report_preserves_the_verdict_and_persists_one_alert(string $verdict, string $state): void
    {
        $this->bindFacts($verdict);
        $reporter = Mockery::mock(CrisisReporter::class);
        $reporter->shouldReceive('report')->once()->andThrow(new LogicException('fork unavailable'));
        $this->app->instance(CrisisReporter::class, $reporter);
        Log::spy();

        self::assertSame($state, $this->screen()['state']);
        $alert = DB::table('carrier_outbox')->where('name', 'moderation.crisis.fork_failed')->sole();
        $payload = json_decode($alert->payload, true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('school_messenger', $payload['surface']);
        self::assertTrue(Str::isUuid($payload['prescreen_task_id']));
        self::assertSame($payload['school_id'], $alert->origin_scope_id);
        self::assertSame('school', $alert->origin_scope_type);
        Log::shouldHaveReceived('warning')->once()->with('moderation.crisis_fork_failed', Mockery::on(
            fn (array $context): bool => $context['message'] === 'fork unavailable'
                && $context['school_id'] === $payload['school_id']
                && $context['prescreen_task_id'] === $payload['prescreen_task_id'],
        ));
    }

    public function test_no_risk_label_never_invokes_the_crisis_collaborators(): void
    {
        $this->bindFacts('allow', risk: false);
        $reporter = Mockery::mock(CrisisReporter::class);
        $reporter->shouldNotReceive('report');
        $this->app->instance(CrisisReporter::class, $reporter);

        self::assertSame('published', $this->screen()['state']);
        self::assertSame(0, DB::table('carrier_outbox')->where('name', 'moderation.crisis.fork_failed')->count());
    }

    private function bindFacts(string $verdict, bool $risk = true): void
    {
        $entitlement = Mockery::mock(EntitlementPort::class);
        $entitlement->shouldReceive('isAgentEnabled')->once()->andReturn(true);
        $this->app->instance(EntitlementPort::class, $entitlement);
        $runner = Mockery::mock(AgentRunner::class);
        $runner->shouldReceive('run')->times($risk ? 2 : 1)->andReturnUsing(function (AgentRunRequest $request) use ($verdict, $risk): AgentRunHandle {
            self::assertSame(0, DB::transactionLevel());
            $id = (string) Str::uuid7();
            if ($request->agentCode === 'moderation') {
                app(PrescreenVerdictExtractor::class)->remember($id, [
                    'verdict' => $verdict, 'labels' => $risk ? ['crisis_risk'] : [],
                    'reasons' => ['Policy violation'], 'case_id' => 'case-1',
                ]);
            } else {
                self::assertSame('crisis', $request->agentCode);
                self::assertSame(app(TenantContext::class)->key()->id, $request->schoolId);
            }

            return new AgentRunHandle($id, 'completed');
        });
        $this->app->instance(AgentRunner::class, $runner);
        $tasks = Mockery::mock(AgentTaskReader::class);
        $parser = Mockery::mock(CrisisDetectionParser::class);
        if ($risk) {
            $tasks->shouldReceive('output')->once()->andReturn(['detected' => true]);
            $parser->shouldReceive('parse')->once()->with(['detected' => true])->andReturn(new CrisisDetectionResult(true, 'danger', 0.9, 'fragment'));
        } else {
            $tasks->shouldNotReceive('output');
            $parser->shouldNotReceive('parse');
        }
        $this->app->instance(AgentTaskReader::class, $tasks);
        $this->app->instance(CrisisDetectionParser::class, $parser);
    }

    /** @param array<string, mixed> $changes
     * @return array<string, mixed>
     */
    private function screen(array $changes = []): array
    {
        $school = (string) Str::uuid7();

        return app(TenantContext::class)->runFor(new TenantKey('school', $school), fn (): array => app(PrescreenAdapter::class)->screen([
            'school_id' => $school, 'student_id' => (string) Str::uuid7(), 'body' => 'private source body',
            'age_band' => 'child', 'surface' => 'school_messenger', 'subject_type' => 'msg_messages',
            'content_ref' => 'message-ref', ...$changes,
        ]));
    }
}
