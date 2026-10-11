<?php

declare(strict_types=1);

namespace Platform\Tests\Feature\Erasure;

use Edufy\Kernel\Audit\AuditPort;
use Edufy\Kernel\Lifecycle\ErasureHandler;
use Edufy\Kernel\Lifecycle\ErasureReport;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\CapabilityUnavailable;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Platform\Application\Erasure\DetectOverdueRequests;
use Platform\Application\Erasure\RunErasure;
use Platform\Application\Erasure\SubmitErasureRequest;
use Platform\Contracts\DataLifecycleRegistry;
use Platform\Domain\Erasure\ErasureStatus;
use Platform\Domain\Models\AuditLog;
use Platform\Domain\Models\ErasureRequest;
use Platform\Tests\Support\CanonicalReferenceStub;
use Tests\TestCase;

final class ErasureTest extends TestCase
{
    use DatabaseMigrations;

    private TenantContext $tenant;

    private string $subject;

    private string $actor;

    private string $school;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tenant = app(TenantContext::class);
        $this->subject = (string) Str::uuid();
        $this->actor = (string) Str::uuid();
        $this->school = (string) Str::uuid();
        CanonicalReferenceStub::install();
    }

    private function submit(): ErasureRequest
    {
        return app(SubmitErasureRequest::class)->execute(subjectUserId: $this->subject, requestedBy: $this->actor);
    }

    private function runRequest(ErasureRequest $request): ErasureRequest
    {
        return app(RunErasure::class)->execute(requestId: $request->id);
    }

    public function test_missing_contour_report_leaves_request_in_progress_and_retry_completes_with_one_audit(): void
    {
        $registry = app(DataLifecycleRegistry::class);
        $registry->registerErasure(contour: 'failure_fixture', handler: ErasureMissingReport::class, models: []);
        $this->tenant->runFor(TenantKey::platform(), function (): void {
            $request = $this->submit();
            try {
                $this->runRequest($request);
                $this->fail('Expected missing report');
            } catch (\LogicException $exception) {
                $this->assertStringContainsString('Missing erasure report', $exception->getMessage());
            }
            $this->assertSame(ErasureStatus::InProgress, $request->refresh()->status);
            $this->assertNull($request->completed_at);
            $this->assertSame(0, AuditLog::query()->where('action', 'privacy.erasure.completed')->count());
            app()->bind(ErasureMissingReport::class, ErasureRecoveredReport::class);
            $this->assertSame(ErasureStatus::Completed, $this->runRequest($request)->status);
            $this->assertSame(1, AuditLog::query()->where('action', 'privacy.erasure.completed')->count());
        });
    }

    public function test_overdue_detector_excludes_terminal_and_future_requests_and_respects_context(): void
    {
        $this->tenant->runFor(TenantKey::platform(), function (): void {
            $request = $this->submit();
            $request->forceFill(['requested_at' => now()->subDays(40), 'sla_due_at' => now()->subDay()])->save();
            $this->assertSame([$request->id], app(DetectOverdueRequests::class)->execute());
            $this->runRequest($request);
            $this->assertSame([], app(DetectOverdueRequests::class)->execute());
        });
        $this->tenant->runFor(new TenantKey('school', $this->school), function (): void {
            $request = $this->submit();
            $this->assertSame([], app(DetectOverdueRequests::class)->execute());
            $request->forceFill(['requested_at' => now()->subDays(40), 'sla_due_at' => now()->subDay()])->save();
            $this->assertSame([$request->id], app(DetectOverdueRequests::class)->execute());
        });
        $this->tenant->runFor(TenantKey::platform(), fn () => $this->assertSame([], app(DetectOverdueRequests::class)->execute()));
    }

    public function test_two_real_connections_cannot_execute_the_same_subject_concurrently(): void
    {
        $this->tenant->runFor(TenantKey::platform(), function (): void {
            $request = $this->submit();
            config(['database.connections.erasure_peer' => config('database.connections.pgsql')]);
            $peer = DB::connection('erasure_peer');
            $key = 'erasure:'.$this->subject;
            $peer->select(query: 'SELECT pg_advisory_lock(hashtextextended(?, 0))', bindings: [$key]);
            try {
                try {
                    $this->runRequest($request);
                    $this->fail('Expected subject lock rejection');
                } catch (\LogicException $exception) {
                    $this->assertStringContainsString('already running', $exception->getMessage());
                }
                $this->assertSame(ErasureStatus::Received, $request->refresh()->status);
            } finally {
                $peer->select(query: 'SELECT pg_advisory_unlock(hashtextextended(?, 0))', bindings: [$key]);
                DB::purge('erasure_peer');
            }
            $this->assertSame(ErasureStatus::Completed, $this->runRequest($request)->status);
        });
    }

    public function test_failed_audit_never_closes_the_request_and_retry_restores_the_tail(): void
    {
        $this->tenant->runFor(TenantKey::platform(), function (): void {
            $request = $this->submit();
            $failed = \Mockery::mock(AuditPort::class);
            $failed->shouldReceive('write')->once()->andThrow(new \RuntimeException('audit unavailable'));
            try {
                (new RunErasure(registry: app(DataLifecycleRegistry::class), audit: $failed))->execute(requestId: $request->id);
                $this->fail('Expected audit failure');
            } catch (\RuntimeException $exception) {
                $this->assertSame('audit unavailable', $exception->getMessage());
            }
            $this->assertSame(ErasureStatus::InProgress, $request->refresh()->status);
            $this->assertNull($request->completed_at);
            $this->assertSame(ErasureStatus::Completed, $this->runRequest($request)->status);
            $this->assertSame(1, AuditLog::query()->where('action', 'privacy.erasure.completed')->count());
        });
    }

    public function test_time_budget_exhaustion_leaves_a_nonterminal_retryable_request(): void
    {
        $this->tenant->runFor(TenantKey::platform(), function (): void {
            $request = $this->submit();
            try {
                app(RunErasure::class)->execute(requestId: $request->id, deadline: microtime(true) - 1);
                $this->fail('Expected budget exhaustion');
            } catch (\LogicException $exception) {
                $this->assertStringContainsString('time budget exhausted', $exception->getMessage());
            }
            $this->assertSame(ErasureStatus::InProgress, $request->refresh()->status);
            $this->assertNull($request->completed_at);
            $this->assertSame(ErasureStatus::Completed, $this->runRequest($request)->status);
        });
    }

    public function test_erasure_scheduler_and_command_are_registered_and_bounded(): void
    {
        $this->assertArrayHasKey('erasure:run', $this->app->make(Kernel::class)->all());
        $events = app(Schedule::class)->events();
        $this->assertNotEmpty(array_filter($events, fn ($event) => str_contains($event->command ?? '', 'erasure:run')));
        // Catalog keeps platform.console.runerasurecommand closed. B4.2 admits erasure recovery.
        // Until then the command fails closed for every limit, and RunErasure is the executable path.
        foreach ([1, 0] as $limit) {
            try {
                $this->artisan('erasure:run', ['--limit' => $limit]);
                $this->fail('erasure:run must stay closed');
            } catch (CapabilityUnavailable $exception) {
                $this->assertStringContainsString('platform.console.runerasurecommand', $exception->getMessage());
            }
        }
        $this->tenant->runFor(TenantKey::platform(), function (): void {
            $request = $this->submit();
            $this->assertSame(ErasureStatus::Completed, $this->runRequest($request)->status);
            $this->assertSame(1, ErasureRequest::query()->where('status', 'completed')->count());
        });
    }
}

final readonly class ErasureMissingReport implements ErasureHandler
{
    public function erase(string $subjectUserId, ?float $deadline = null): ?ErasureReport
    {
        return null;
    }
}

final readonly class ErasureRecoveredReport implements ErasureHandler
{
    public function erase(string $subjectUserId, ?float $deadline = null): ?ErasureReport
    {
        return new ErasureReport(action: 'retain', retentionBasis: 'Fixture hold');
    }
}
