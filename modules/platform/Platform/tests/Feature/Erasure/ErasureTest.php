<?php

declare(strict_types=1);

namespace Platform\Tests\Feature\Erasure;

use Edufy\Kernel\Audit\AuditPort;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Platform\Application\Erasure\DetectOverdueRequests;
use Platform\Application\Erasure\RunErasure;
use Platform\Application\Erasure\SubmitErasureRequest;
use Platform\Application\Lifecycle\LifecycleCoordinator;
use Platform\Domain\Erasure\ErasureStatus;
use Platform\Domain\Models\AuditLog;
use Platform\Domain\Models\ErasureRequest;
use Platform\Domain\Models\LifecycleAcknowledgement;
use Platform\Domain\Models\LifecycleCommand;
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

    private function acknowledgeOwners(ErasureRequest $request, string $disposition = 'retained'): void
    {
        $commands = LifecycleCommand::query()->where('request_id', $request->id)->where('version', $request->version)->where('owner', '!=', 'platform')->orderBy('owner')->get();
        foreach ($commands as $command) {
            if (in_array($command->status, ['deleted', 'retained', 'held', 'blocked', 'uncertain'], true)) {
                continue;
            }
            app(LifecycleCoordinator::class)->acknowledge(owner: $command->owner, commandId: $command->id, version: $command->version, disposition: $disposition);
        }
    }

    public function test_missing_owner_ack_stays_unfinished_and_retry_completes_with_one_audit(): void
    {
        $this->tenant->runFor(TenantKey::platform(), function (): void {
            $request = $this->submit();
            $ran = $this->runRequest($request);
            $this->assertNotSame(ErasureStatus::Completed, $ran->status);
            $this->assertNull($ran->completed_at);
            $this->assertSame(0, AuditLog::query()->where('action', 'privacy.erasure.completed')->count());
            $this->assertSame(1, LifecycleCommand::query()->where('request_id', $request->id)->where('owner', 'identity')->count());
            $this->acknowledgeOwners(request: $request);
            $this->assertSame(ErasureStatus::Completed, $this->runRequest($request)->status);
            $this->runRequest($request);
            $this->assertSame(1, AuditLog::query()->where('action', 'privacy.erasure.completed')->count());
            $this->assertSame(1, LifecycleAcknowledgement::query()->where('request_id', $request->id)->where('owner', 'files')->count());
        });
    }

    public function test_overdue_detector_excludes_terminal_and_future_requests_and_respects_context(): void
    {
        $this->tenant->runFor(TenantKey::platform(), function (): void {
            $request = $this->submit();
            $request->forceFill(['requested_at' => now()->subDays(40), 'sla_due_at' => now()->subDay()])->save();
            $this->assertSame([$request->id], app(DetectOverdueRequests::class)->execute());
            $this->acknowledgeOwners(request: $request);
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
            $this->acknowledgeOwners(request: $request);
            $this->assertSame(ErasureStatus::Completed, $this->runRequest($request)->status);
        });
    }

    public function test_failed_audit_never_closes_the_request_and_retry_restores_the_tail(): void
    {
        $this->tenant->runFor(TenantKey::platform(), function (): void {
            $request = $this->submit();
            $this->acknowledgeOwners(request: $request);
            $failed = \Mockery::mock(AuditPort::class);
            $failed->shouldReceive('write')->once()->andThrow(new \RuntimeException('audit unavailable'));
            try {
                (new RunErasure(coordinator: new LifecycleCoordinator(audit: $failed)))->execute(requestId: $request->id);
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
            $this->assertNotNull(LifecycleCommand::query()->where('request_id', $request->id)->where('version', $request->version)->whereNotNull('checkpoint')->first());
            $this->acknowledgeOwners(request: $request);
            $this->assertSame(ErasureStatus::Completed, $this->runRequest($request)->status);
        });
    }

    public function test_erasure_scheduler_and_command_are_registered_and_bounded(): void
    {
        $this->assertArrayHasKey('erasure:run', $this->app->make(Kernel::class)->all());
        $events = app(Schedule::class)->events();
        $this->assertNotEmpty(array_filter($events, fn ($event) => str_contains($event->command ?? '', 'erasure:run')));
        $this->artisan('erasure:run', ['--limit' => 0])->assertFailed();
        $this->tenant->runFor(TenantKey::platform(), function (): void {
            $request = $this->submit();
            $this->artisan('erasure:run', ['--limit' => 1])->assertSuccessful();
            $this->assertNotSame(ErasureStatus::Completed, $request->refresh()->status);
            $this->assertSame(0, ErasureRequest::query()->where('status', 'completed')->count());
        });
    }

    public function test_previous_version_ack_does_not_satisfy_the_current_version(): void
    {
        $this->tenant->runFor(TenantKey::platform(), function (): void {
            $request = $this->submit();
            $identity = LifecycleCommand::query()->where('request_id', $request->id)->where('owner', 'identity')->firstOrFail();
            app(LifecycleCoordinator::class)->acknowledge(owner: 'identity', commandId: $identity->id, version: 1, disposition: 'deleted');
            app(LifecycleCoordinator::class)->advance(requestId: $request->id);
            $request->refresh();
            $this->assertSame(2, $request->version);
            $this->assertNotSame(ErasureStatus::Completed, $this->runRequest($request)->status);
            $this->acknowledgeOwners(request: $request, disposition: 'retained');
            $ran = $this->runRequest($request);
            $this->assertSame(ErasureStatus::Completed, $ran->status);
            $this->assertSame(0, LifecycleAcknowledgement::query()->where('command_id', $identity->id)->where('version', 2)->count());
        });
    }

    public function test_hold_blocks_completion_and_duplicate_ack_does_not_add_a_row(): void
    {
        $this->tenant->runFor(TenantKey::platform(), function (): void {
            $request = $this->submit();
            $files = LifecycleCommand::query()->where('request_id', $request->id)->where('owner', 'files')->firstOrFail();
            app(LifecycleCoordinator::class)->acknowledge(owner: 'files', commandId: $files->id, version: 1, disposition: 'held');
            app(LifecycleCoordinator::class)->acknowledge(owner: 'files', commandId: $files->id, version: 1, disposition: 'held');
            $this->assertSame(1, LifecycleAcknowledgement::query()->where('command_id', $files->id)->count());
            $this->acknowledgeOwners(request: $request);
            $this->assertSame(ErasureStatus::Blocked, $this->runRequest($request)->status);
            $this->assertSame(0, AuditLog::query()->where('action', 'privacy.erasure.completed')->count());
        });
    }
}
