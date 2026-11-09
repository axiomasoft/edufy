<?php

declare(strict_types=1);

namespace AiCore\Tests\Feature\Run;

use AiCore\Application\Maintenance\EnsureTaskPartitions;
use AiCore\Application\Ports\Commerce\CommerceReservations;
use AiCore\Application\Ports\Commerce\EntitlementPort;
use AiCore\Application\Run\MaintainRunLeases;
use AiCore\Application\Run\RecordRunIntent;
use AiCore\Contracts\AgentRunner;
use AiCore\Contracts\AgentRunRequest;
use AiCore\Contracts\AgentTaskReader;
use AiCore\Database\Seeders\AiAgentsSeeder;
use AiCore\Domain\Enums\AiTaskStatus;
use AiCore\Domain\Models\AiAgent;
use AiCore\Domain\Models\AiRunExecution;
use AiCore\Domain\Models\AiRunIntent;
use AiCore\Domain\Models\AiTask;
use AiCore\Infrastructure\Clients\Commerce\HttpBillingClient;
use AiCore\Infrastructure\Clients\Platform\HttpAcknowledgedLifecycleSchoolDirectory;
use AiCore\Tests\Support\AiPolicy;
use AiCore\Tests\Support\LocalAuditRow;
use AiCore\Tests\Support\SchoolRef;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Testing\CommittedDatabase;
use Edufy\Testing\OwnerRuntimeFixture;
use Edufy\Testing\ServiceTestCase;
use Edufy\Tools\Testing\OwnerApplications;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\OwnerEndpoint;
use Edufy\Wire\Client\WireClient;
use Edufy\Wire\Contracts\ContractCatalog;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Exception\ProcessSignaledException;
use Symfony\Component\Process\Process;

require_once dirname(__DIR__, 6).'/tools/testing/OwnerApplications.php';

/** Real AI runtime processes, installed Commerce bindings and owner HTTP; test-owned policy/funding and model fixtures. */
final class RunLeaseRuntimeTest extends ServiceTestCase
{
    use CommittedDatabase;

    private OwnerApplications $owners;

    private array $processes = [];

    private string $school;

    private string $account;

    private string $execution;

    private string $url;

    private string $secret;

    private string $trace;

    private string $provider;

    private CommerceReservations $port;

    private array $savedEnv = [];

    protected function setUp(): void
    {
        parent::setUp();
        AiPolicy::forPlatform();
        $this->seed(AiAgentsSeeder::class);
        app(EnsureTaskPartitions::class)->execute();
        $this->school = SchoolRef::create()->id;
        $this->owners = new OwnerApplications;
        $seed = $this->commerce(['action' => 'seed']);
        self::assertSame('commerce_runtime', $seed['login']);
        $this->account = $seed['account'];
        OwnerRuntimeFixture::connect();
        self::assertSame('ai_runtime', DB::selectOne('SELECT session_user AS login')->login);
        $this->secret = bin2hex(random_bytes(24));
        $this->url = $this->owners->serve('commerce', [
            ['caller' => 'ai', 'sha256' => hash('sha256', $this->secret), 'testing' => true,
                'operations' => ['commerce.entitlements.check', 'commerce.reservations.reserve', 'commerce.reservations.renew', 'commerce.reservations.status', 'commerce.reservations.capture', 'commerce.reservations.release']],
            ['caller' => 'ai', 'sha256' => hash('sha256', $this->secret.'ungranted'), 'testing' => true,
                'operations' => ['commerce.reservations.status']],
        ]);
        foreach (['AI_COMMERCE_URL' => $this->url, 'AI_COMMERCE_CREDENTIAL' => $this->secret] as $name => $value) {
            $this->savedEnv[$name] = getenv($name);
            putenv($name.'='.$value);
        }
        $this->port = app(CommerceReservations::class);
        self::assertInstanceOf(HttpBillingClient::class, $this->port);
        self::assertInstanceOf(HttpBillingClient::class, app(EntitlementPort::class));
        $this->scope(function (): void {
            AiAgent::query()->where('code', 'lesson_summary')->update(['credit_price' => '10.0000']);
            $handle = app(AgentRunner::class)->run(new AgentRunRequest('lesson_summary', $this->school, ['prompt' => 'lease fixture'],
                subjectType: 'lsn_lessons', subjectId: (string) Str::uuid7(), initiatedBy: '01920000-0000-7000-8000-0000000000b1', operationId: (string) Str::uuid7()));
            $this->execution = AiRunExecution::query()->where('ai_run_executions.school_id', $this->school)->where('task_id', $handle->taskId)->sole()->id;
        });
        $dir = base_path('storage/framework/testing/runs/'.getenv('TEST_RUN_ID'));
        $this->trace = $dir.'/lease-'.Str::uuid7().'.jsonl';
        $this->provider = $dir.'/provider-'.Str::uuid7();
    }

    protected function tearDown(): void
    {
        foreach ($this->processes as $process) {
            if ($process->isRunning()) {
                $process->stop(0, SIGKILL);
            }
        }
        $this->owners->stop();
        if (isset($this->trace) && is_file($this->trace)) {
            $evidence = dirname(__DIR__, 6).'/storage/hybrid/run-lease-reconciliation';
            is_dir($evidence) || mkdir($evidence, 0775, true);
            copy($this->trace, $evidence.'/runtime-'.getenv('TEST_RUN_ID').'-'.$this->name().'-'.substr(hash('sha256', $this->nameWithDataSet()), 0, 8).'.jsonl');
        }
        app(TenantContext::class)->clear();
        foreach ($this->savedEnv as $name => $value) {
            putenv($value === false ? $name : $name.'='.$value);
        }
        OwnerRuntimeFixture::restore();
        parent::tearDown();
    }

    public function test_separate_lease_workers_maintain_blocking_work_then_retain_expiry_and_settle_late_success(): void
    {
        $original = now()->addSeconds(3)->toIso8601String();
        $this->leaseUntil($original);
        $work = $this->startProvider();
        $barrier = $this->provider.'.status';
        $left = $this->worker(['action' => 'lease', 'status_barrier' => $barrier]);
        $left->start();
        $this->waitFor($barrier.'.entered');
        self::assertSame(0, $this->runWorker(['action' => 'lease'])['report'][$this->school]['checked']);
        touch($barrier);
        $left->wait();
        self::assertTrue($left->isSuccessful(), $left->getErrorOutput());
        self::assertSame(1, json_decode($left->getOutput(), true)['report'][$this->school]['confirmed']);
        while (time() <= strtotime($original)) {
            usleep(20_000);
        }
        self::assertTrue($work->isRunning());
        self::assertSame('reserved', $this->port->status($this->intent()->reservation_id)->outcome);
        $this->leaseUntil(now()->subSecond()->toIso8601String());
        $this->dueLease();
        self::assertSame(1, $this->runWorker(['action' => 'lease'])['report'][$this->school]['operator_needed']);
        self::assertSame('operator_needed', $this->intent()->reason);
        $this->competingDebits();
        $held = $this->commerce(['action' => 'inspect', 'account' => $this->account]);
        self::assertSame('11.0000', $held['balance']);
        self::assertSame(0, $held['captures']);
        self::assertSame(0, $held['expiry']);
        self::assertSame('reserved', $held['state']);
        self::assertCount(1, $this->calls('renew'));
        self::assertSame([], $this->calls('release'));
        self::assertSame('rejected', $this->port->renew((string) Str::uuid7(), $this->intent()->reservation_id, 900)->outcome);
        self::assertSame('rejected', $this->port->renew((string) Str::uuid7(), (string) Str::uuid7(), 900)->outcome);
        file_put_contents($this->provider, 'success');
        $work->wait();
        self::assertTrue($work->isSuccessful(), $work->getErrorOutput());
        self::assertSame('published', $this->execution()->state);
        self::assertSame('captured', $this->intent()->state);
        $settled = $this->commerce(['action' => 'inspect', 'account' => $this->account]);
        self::assertSame('1.0000', $settled['balance']);
        self::assertSame(1, $settled['captures']);
        // Existing Commerce consume emits a ledger event; only adjustments emit a ledger audit.
        self::assertSame(0, $settled['audit']);
        self::assertGreaterThan(0, $settled['outbox']);
        $this->scope(function (): void {
            self::assertGreaterThan(0, LocalAuditRow::query()->count());
            self::assertSame(3, AiTask::query()->whereKey($this->execution()->task_id)->sole()->tokens_out);
        });
        $this->assertOutsideIo();
    }

    public function test_lost_renew_reply_and_sigkill_recover_by_status_without_a_second_extension(): void
    {
        $this->leaseUntil(now()->addSeconds(120)->toIso8601String());
        $work = $this->startProvider();
        $this->runWorker(['action' => 'lease', 'lose_renew_reply' => true]);
        $first = $this->intent()->lease_maintenance;
        self::assertSame('unknown', $first['outcome']);
        self::assertSame(900, $first['lease_seconds']);
        $before = $this->commerce(['action' => 'inspect', 'account' => $this->account, 'operation' => $first['operation_id']]);
        self::assertSame('service:ai', $before['command']['authorization_binding']);
        $this->dueLease();
        self::assertSame(1, $this->runWorker(['action' => 'lease'])['report'][$this->school]['confirmed']);
        self::assertSame($first['operation_id'], $this->intent()->lease_maintenance['operation_id']);
        self::assertCount(1, $this->calls('renew'));
        $this->leaseUntil(now()->addSeconds(120)->toIso8601String());
        $this->dueLease();
        $killed = $this->worker(['action' => 'lease', 'kill_after_renew' => true]);
        try {
            $killed->run();
        } catch (ProcessSignaledException) {
            // Expected owner commit / reply boundary kill, observed below on the actual child process.
        }
        self::assertTrue($killed->hasBeenSignaled());
        self::assertSame(SIGKILL, $killed->getTermSignal());
        $pending = $this->intent()->lease_maintenance;
        self::assertSame('pending', $pending['outcome']);
        $this->dueLease();
        self::assertSame(1, $this->runWorker(['action' => 'lease'])['report'][$this->school]['confirmed']);
        self::assertSame($pending['operation_id'], $this->intent()->lease_maintenance['operation_id']);
        self::assertCount(2, $this->calls('renew'));
        self::assertNotSame($first['operation_id'], $pending['operation_id']);
        $after = $this->commerce(['action' => 'inspect', 'account' => $this->account, 'operation' => $pending['operation_id']]);
        self::assertSame('service:ai', $after['command']['authorization_binding']);
        $work->signal(SIGKILL);
        $work->wait();
        $this->leaseUntil(now()->subSecond()->toIso8601String());
        $this->dueLease();
        $this->runWorker(['action' => 'lease']);
        $this->runWorker(['action' => 'work']);
        self::assertSame('operator_needed', $this->intent()->reason);
        self::assertSame('reserved', $this->commerce(['action' => 'inspect', 'account' => $this->account])['state']);
        self::assertCount(1, $this->calls('provider'));
        self::assertSame([], $this->calls('release'));
        $this->assertOutsideIo();
    }

    public function test_stale_heartbeat_reply_is_fenced_and_same_command_replay_cannot_extend_twice(): void
    {
        $this->leaseUntil(now()->addSeconds(120)->toIso8601String());
        $this->startProvider();
        $barrier = $this->provider.'.stale';
        $left = $this->worker(['action' => 'lease', 'status_barrier' => $barrier]);
        $left->start();
        $this->waitFor($barrier.'.entered');
        $old = $this->intent()->lease_maintenance;
        $this->dueLease();
        self::assertSame(1, $this->runWorker(['action' => 'lease'])['report'][$this->school]['confirmed']);
        $new = $this->intent()->lease_maintenance;
        $until = $this->intent()->lease_expires_at;
        $owner = $this->commerce(['action' => 'inspect', 'account' => $this->account]);
        touch($barrier);
        $left->wait();
        self::assertTrue($left->isSuccessful(), $left->getErrorOutput());
        self::assertSame(0, json_decode($left->getOutput(), true)['report'][$this->school]['confirmed']);
        self::assertSame($new, $this->intent()->lease_maintenance);
        self::assertTrue($until->equalTo($this->intent()->lease_expires_at));
        self::assertSame([$old['operation_id']], array_values(array_unique(array_column($this->calls('renew'), 'operation_id'))));
        self::assertSame($owner['revision'], $this->commerce(['action' => 'inspect', 'account' => $this->account])['revision']);
        $this->assertOutsideIo();
    }

    public function test_unknown_provider_outcome_retains_custody_and_never_releases_or_repeats_provider(): void
    {
        $work = $this->startProvider();
        file_put_contents($this->provider, 'unknown');
        $work->wait();
        self::assertTrue($work->isSuccessful(), $work->getErrorOutput());
        $this->scope(fn () => AiRunIntent::query()->where('ai_run_intents.school_id', $this->school)->update(['updated_at' => now()->subMinutes(2), 'reconcile_after' => now()->subMinute()]));
        $this->runWorker(['action' => 'reconcile']);
        $this->runWorker(['action' => 'work']);
        self::assertSame('operator_needed', $this->intent()->reason);
        self::assertSame('uncertain', $this->execution()->state);
        self::assertSame('reserved', $this->commerce(['action' => 'inspect', 'account' => $this->account])['state']);
        self::assertCount(1, $this->calls('provider'));
        self::assertSame([], $this->calls('release'));
        self::assertSame([], $this->calls('capture'));
    }

    public static function settlementLosses(): array
    {
        return [[false], [true]];
    }

    #[DataProvider('settlementLosses')]
    public function test_two_settlement_workers_recover_lost_capture_reply_after_expiry_without_duplicate_dispatch(bool $applied): void
    {
        $work = $this->startProvider(['lose_capture_reply' => $applied, 'skip_capture' => ! $applied]);
        $this->leaseUntil(now()->subSecond()->toIso8601String());
        file_put_contents($this->provider, 'success');
        $work->wait();
        self::assertTrue($work->isSuccessful(), $work->getErrorOutput());
        self::assertSame('result_ready', $this->execution()->state);
        self::assertSame('unknown', $this->intent()->settlement_outcome);
        $this->scope(fn () => AiRunIntent::query()->where('ai_run_intents.school_id', $this->school)->update(['updated_at' => now()->subMinutes(2), 'reconcile_after' => now()->subMinute()]));
        $left = $this->worker(['action' => 'reconcile']);
        $right = $this->worker(['action' => 'reconcile']);
        $left->start();
        $right->start();
        $left->wait();
        $right->wait();
        self::assertTrue($left->isSuccessful(), $left->getErrorOutput());
        self::assertTrue($right->isSuccessful(), $right->getErrorOutput());
        self::assertSame('published', $this->execution()->state);
        self::assertSame('captured', $this->intent()->state);
        self::assertSame(1, $this->commerce(['action' => 'inspect', 'account' => $this->account])['captures']);
        self::assertCount(1, $this->calls('provider'));
        self::assertCount($applied ? 1 : 2, $this->calls('capture'));
        self::assertCount(1, array_unique(array_column($this->calls('capture'), 'operation_id')));
        $this->assertOutsideIo();
    }

    public function test_pre_dispatch_expiry_refuses_provider(): void
    {
        $this->leaseUntil(now()->subSecond()->toIso8601String());
        $this->runWorker(['action' => 'work']);
        self::assertSame([], $this->calls('provider'));
        self::assertSame('lease_expired_before_dispatch', $this->intent()->reconcile_error);
        self::assertSame('queued', $this->execution()->state);
        self::assertSame('reserved', $this->commerce(['action' => 'inspect', 'account' => $this->account])['state']);
    }

    public function test_expired_never_dispatched_release_reconciles_a_lost_confirmed_reply(): void
    {
        $this->leaseUntil(now()->subSecond()->toIso8601String());
        $this->runWorker(['action' => 'settle', 'settlement' => 'release', 'lose_release_reply' => true]);
        self::assertSame('unknown', $this->intent()->settlement_outcome);
        $this->scope(fn () => AiRunIntent::query()->where('ai_run_intents.school_id', $this->school)->update(['updated_at' => now()->subMinutes(2), 'reconcile_after' => now()->subMinute()]));
        $this->runWorker(['action' => 'reconcile']);
        self::assertSame('released', $this->execution()->state);
        self::assertSame('released', $this->intent()->state);
        self::assertSame('10.0000', $this->commerce(['action' => 'inspect', 'account' => $this->account])['balance']);
        self::assertSame([], $this->calls('provider'));
        self::assertCount(1, $this->calls('release'));
    }

    public static function confirmationCrashes(): array
    {
        return ['worker capture' => ['capture', false], 'worker release' => ['release', false],
            'reconciler capture' => ['capture', true], 'reconciler release' => ['release', true]];
    }

    #[DataProvider('confirmationCrashes')]
    public function test_sigkill_after_confirmation_commit_recovers_local_finalization_without_a_failure_marker(string $action, bool $reconciler): void
    {
        $extra = $reconciler ? ['lose_'.$action.'_reply' => true] : ['kill_after_confirmation_commit' => true];
        if ($action === 'capture') {
            $process = $this->startProvider($extra);
            file_put_contents($this->provider, 'success');
        } else {
            $process = $this->worker(['action' => 'settle', 'settlement' => 'release'] + $extra);
            $process->start();
        }
        try {
            $process->wait();
        } catch (ProcessSignaledException) {
            // The actual child is killed immediately after its confirmation transaction commits.
        }
        if ($reconciler) {
            self::assertTrue($process->isSuccessful(), $process->getErrorOutput());
            self::assertSame('unknown', $this->intent()->settlement_outcome);
            $this->scope(function (): void {
                // Confirmation on the last financial attempt must still allow the first local attempt.
                AiRunIntent::query()->where('ai_run_intents.school_id', $this->school)->update([
                    'updated_at' => now()->subMinutes(2), 'reconcile_after' => now()->subMinute(), 'reconcile_attempts' => 4]);
            });
            $process = $this->worker(['action' => 'reconcile', 'kill_after_confirmation_commit' => true]);
            try {
                $process->run();
            } catch (ProcessSignaledException) {
                // Same durable window, reached through status reconciliation of a lost owner reply.
            }
        }
        self::assertTrue($process->hasBeenSignaled());
        self::assertSame(SIGKILL, $process->getTermSignal());
        $intent = $this->intent();
        self::assertSame($action === 'capture' ? 'captured' : 'released', $intent->state);
        self::assertSame('confirmed', $intent->settlement_outcome);
        self::assertNull($intent->reconcile_error);
        self::assertTrue($intent->reconcile_enabled);
        self::assertSame($action === 'capture' ? 'result_ready' : 'queued', $this->execution()->state);
        $this->scope(fn () => self::assertNull(app(AgentTaskReader::class)->output($intent->task_id)));
        self::assertSame($action === 'capture' ? 1 : 0, $this->commerce(['action' => 'inspect', 'account' => $this->account])['captures']);
        $calls = count($this->calls($action));
        $statuses = count($this->calls('status'));
        $this->runWorker(['action' => 'reconcile', 'now' => now()->addMinutes(20)->toIso8601String()]);
        $this->runWorker(['action' => 'reconcile', 'now' => now()->addMinutes(40)->toIso8601String()]);
        self::assertSame($action === 'capture' ? 'published' : 'released', $this->execution()->state);
        self::assertFalse($this->intent()->reconcile_enabled);
        self::assertNull($this->intent()->reconcile_error);
        self::assertSame($intent->settlement_operation_id, $this->intent()->settlement_operation_id);
        self::assertCount($calls, $this->calls($action));
        self::assertCount($statuses, $this->calls('status'));
        self::assertCount($action === 'capture' ? 1 : 0, $this->calls('provider'));
        $this->scope(function () use ($action, $intent): void {
            $task = AiTask::query()->whereKey($intent->task_id)->sole();
            self::assertSame($action === 'capture' ? 'completed' : 'cancelled', $task->status->value);
            if ($action === 'capture') {
                self::assertSame(2, $task->tokens_in);
                self::assertSame(3, $task->tokens_out);
                self::assertSame(['preview' => 'controlled completion'], app(AgentTaskReader::class)->output($task->id));
            }
        });
        $this->assertOutsideIo();
    }

    public function test_current_owner_entitlement_and_service_grants_guard_admission_dispatch_and_paid_disclosure(): void
    {
        $this->scope(function (): void {
            foreach ([$this->secret.'wrong' => 'wire:unauthenticated', $this->secret.'ungranted' => 'wire:forbidden'] as $secret => $reason) {
                putenv('AI_COMMERCE_CREDENTIAL='.$secret);
                try {
                    app(EntitlementPort::class)->isAgentEnabled($this->school, 'lesson_summary');
                    self::fail('Commerce must reject an unqualified service credential.');
                } catch (CapabilityUnavailable $error) {
                    self::assertSame($reason, $error->reason);
                }
            }
            putenv('AI_COMMERCE_CREDENTIAL='.$this->secret);
            self::assertTrue(app(EntitlementPort::class)->isAgentEnabled($this->school, 'lesson_summary'));
        });
        $this->commerce(['action' => 'entitlement', 'account' => $this->account, 'enabled' => false]);
        $this->scope(function (): void {
            self::assertFalse(app(EntitlementPort::class)->isAgentEnabled($this->school, 'lesson_summary'));
            try {
                $this->admitAnother();
                self::fail('Revoked entitlement must reject new admission.');
            } catch (ValidationException) {
                self::assertSame(1, AiRunIntent::query()->where('ai_run_intents.school_id', $this->school)->count());
            }
        });
        self::assertSame(['dispatch' => 'denied', 'fields' => ['agent_code']], $this->runWorker(['action' => 'work', 'expect_dispatch_denied' => true]));
        self::assertSame('queued', $this->execution()->state);
        self::assertSame([], $this->calls('provider'));
        self::assertSame([], $this->calls('capture'));
        self::assertSame('reserved', $this->commerce(['action' => 'inspect', 'account' => $this->account])['state']);
        $this->commerce(['action' => 'entitlement', 'account' => $this->account, 'enabled' => true]);
        $process = $this->startProvider();
        file_put_contents($this->provider, 'success');
        $process->wait();
        self::assertTrue($process->isSuccessful(), $process->getErrorOutput());
        self::assertSame('published', $this->execution()->state);
        $this->scope(fn () => self::assertSame(['preview' => 'controlled completion'], app(AgentTaskReader::class)->output($this->intent()->task_id)));
        $this->commerce(['action' => 'entitlement', 'account' => $this->account, 'enabled' => false]);
        $this->scope(function (): void {
            self::assertNull(app(AgentTaskReader::class)->output($this->intent()->task_id));
            self::assertFalse(app(AgentTaskReader::class)->isAttested($this->intent()->task_id));
        });
        $this->commerce(['action' => 'entitlement', 'account' => $this->account, 'enabled' => true]);
        $this->scope(function (): void {
            self::assertSame(['preview' => 'controlled completion'], app(AgentTaskReader::class)->output($this->intent()->task_id));
            try {
                $this->admitAnother();
                self::fail('Exhausted owner balance must reject new admission.');
            } catch (ValidationException) {
                self::assertSame(1, AiTask::query()->where('ai_tasks.school_id', $this->school)->count());
                self::assertSame('rejected', AiRunIntent::query()->where('ai_run_intents.school_id', $this->school)->whereNull('task_id')->sole()->state);
            }
        });
        self::assertSame('0.0000', $this->commerce(['action' => 'inspect', 'account' => $this->account])['balance']);
        self::assertCount(1, $this->calls('provider'));
        self::assertCount(1, $this->calls('capture'));
        self::assertSame([], $this->calls('release'));
        $this->assertOutsideIo();
    }

    private function admitAnother(): void
    {
        app(AgentRunner::class)->run(new AgentRunRequest('lesson_summary', $this->school, ['prompt' => 'another operation'],
            subjectType: 'lsn_lessons', subjectId: (string) Str::uuid7(), initiatedBy: '01920000-0000-7000-8000-0000000000b1', operationId: (string) Str::uuid7()));
    }

    public function test_recovery_is_bounded_and_cli_has_an_independent_background_schedule(): void
    {
        $this->leaseUntil(now()->addSeconds(120)->toIso8601String());
        $this->startProvider();
        $operation = null;
        for ($i = 0; $i < MaintainRunLeases::MAX_RECOVERIES; $i++) {
            $this->dueLease();
            $this->runWorker(['action' => 'lease', 'unknown_status' => true]);
            $operation ??= $this->intent()->lease_maintenance['operation_id'];
            self::assertSame($operation, $this->intent()->lease_maintenance['operation_id']);
        }
        self::assertSame('operator_needed', $this->intent()->reason);
        self::assertSame(MaintainRunLeases::MAX_RECOVERIES, $this->intent()->lease_maintenance['recoveries']);
        $this->runWorker(['action' => 'lease']);
        self::assertCount(MaintainRunLeases::MAX_RECOVERIES, $this->calls('status'));
        self::assertSame([], $this->calls('renew'));
        $this->scope(function (): void {
            try {
                DB::transaction(fn () => app(MaintainRunLeases::class)->execute($this->school));
                self::fail('Ambient lease IO allowed.');
            } catch (\LogicException $error) {
                self::assertStringContainsString('outside a transaction', $error->getMessage());
            }
        });
        $events = array_values(array_filter(app(Schedule::class)->events(), fn ($event): bool => str_contains($event->command ?? '', 'ai:runs:leases')));
        self::assertCount(1, $events);
        self::assertTrue($events[0]->runInBackground);
        self::assertTrue($events[0]->withoutOverlapping);
        $this->assertOutsideIo();
    }

    public function test_all_school_lease_entrypoint_uses_actual_platform_http_current_acknowledgement(): void
    {
        $this->leaseUntil(now()->addSeconds(120)->toIso8601String());
        $this->startProvider();
        $secret = bin2hex(random_bytes(24));
        $url = $this->owners->serve('platform', [['caller' => 'ai', 'sha256' => hash('sha256', $secret), 'testing' => true,
            'operations' => ['platform.lifecycle_school_directory.read']]], ['PLATFORM_AI_ACK_DIRECTORY_CREDENTIAL_SHA256' => hash('sha256', $secret)]);
        $directory = new HttpAcknowledgedLifecycleSchoolDirectory(new WireClient(new ContractCatalog(dirname(__DIR__, 6).'/contracts'),
            new OwnerEndpoint('ai', 'platform', $url, $secret, testing: true)),
            static fn (string $purpose): CallContext => new CallContext(CallContext::uuid(), CallContext::uuid(), ['type' => 'platform', 'owner' => 'platform', 'id' => null, 'purpose' => $purpose]));
        try {
            $directory->schoolIds();
            self::fail('Missing current acknowledgement was accepted as an empty successful sweep.');
        } catch (CapabilityUnavailable) {
            self::assertSame([], $this->calls('renew'));
        }
        $seed = $this->owners->run('platform', 'modules/platform/Platform/tests/Fixtures/government-directory.php', ['schools' => [$this->school]]);
        self::assertSame('platform_runtime', $seed['login']);
        $answer = $this->runWorker(['action' => 'lease', 'all_schools' => true, 'platform_url' => $url, 'platform_secret' => $secret]);
        self::assertSame(0, $answer['exit']);
        self::assertSame(1, $answer['report'][$this->school]['confirmed']);
        self::assertCount(1, $this->calls('provider'));
        self::assertSame([], $this->calls('release'));
        $this->assertOutsideIo();
    }

    public function test_renewal_budget_and_worker_deadline_retain_custody_without_indefinite_extensions(): void
    {
        $this->leaseUntil(now()->addSeconds(120)->toIso8601String());
        $work = $this->startProvider();
        for ($i = 0; $i < MaintainRunLeases::MAX_RENEWALS; $i++) {
            $this->leaseUntil(now()->addSeconds(120)->toIso8601String());
            $this->dueLease();
            self::assertSame(1, $this->runWorker(['action' => 'lease'])['report'][$this->school]['confirmed']);
        }
        $this->leaseUntil(now()->addSeconds(120)->toIso8601String());
        $this->dueLease();
        self::assertSame(1, $this->runWorker(['action' => 'lease'])['report'][$this->school]['operator_needed']);
        self::assertSame('lease_renewal_budget', $this->intent()->reconcile_error);
        self::assertCount(MaintainRunLeases::MAX_RENEWALS, $this->calls('renew'));
        file_put_contents($this->provider, 'success');
        $work->wait();
        self::assertTrue($work->isSuccessful(), $work->getErrorOutput());
        self::assertSame('captured', $this->intent()->state);
        $this->assertOutsideIo();
    }

    public function test_deadline_and_wrong_bindings_never_dispatch_or_renew_another_obligation(): void
    {
        $this->startProvider();
        $beforeDeadline = now()->addSeconds(601)->toIso8601String();
        self::assertSame(0, $this->runWorker(['action' => 'sweep', 'now' => $beforeDeadline])['swept']);
        self::assertSame('running', $this->runWorker(['action' => 'work', 'now' => $beforeDeadline])['state']);
        self::assertCount(1, $this->calls('provider'));
        $answer = $this->runWorker(['action' => 'lease', 'now' => now()->addSeconds(MaintainRunLeases::MAX_RUNNING_SECONDS + 1)->toIso8601String()]);
        self::assertSame(1, $answer['report'][$this->school]['operator_needed']);
        self::assertSame('lease_worker_deadline', $this->intent()->reconcile_error);
        self::assertSame([], $this->calls('status'));
        self::assertSame([], $this->calls('renew'));
        $this->scope(function (): void {
            try {
                app(MaintainRunLeases::class)->execute((string) Str::uuid7());
                self::fail('Wrong school was accepted.');
            } catch (\LogicException) {
                self::assertSame('operator_needed', $this->intent()->reason);
            }
        });
        self::assertSame('reserved', $this->commerce(['action' => 'inspect', 'account' => $this->account])['state']);
    }

    public function test_hundred_future_scheduled_obligations_do_not_starve_a_due_running_obligation_before_expiry(): void
    {
        $this->leaseUntil(now()->addSeconds(120)->toIso8601String());
        $work = $this->startProvider();
        $due = $this->intent()->id;
        $skipped = $this->futureScheduledObligations($due, 100);
        $before = $this->scope(fn () => AiRunIntent::query()->where('ai_run_intents.school_id', $this->school)->whereIn('id', array_keys($skipped))
            ->get()->mapWithKeys(fn (AiRunIntent $row): array => [$row->id => [$row->lease_maintenance, $row->lease_expires_at->toIso8601String(), $row->updated_at->toIso8601String()]])->all());

        // The first pass only examines and rotates the 100 oldest rows: no owner or provider call, no premature redispatch.
        $first = $this->runWorker(['action' => 'lease'])['report'][$this->school];
        self::assertSame(['checked' => 0, 'confirmed' => 0, 'operator_needed' => 0], $first);
        self::assertSame([], $this->calls('status'));
        self::assertSame([], $this->calls('renew'));
        $this->scope(function () use ($before, $skipped): void {
            $after = AiRunIntent::query()->where('ai_run_intents.school_id', $this->school)->whereIn('id', array_keys($skipped))->get()->keyBy('id');
            self::assertCount(100, $after);
            foreach ($before as $id => [$state, $lease, $updatedAt]) {
                // Only the rotation timestamp moves: command identity, body, token and counters stay exact.
                self::assertEquals($state, $after[$id]->lease_maintenance);
                self::assertSame($lease, $after[$id]->lease_expires_at->toIso8601String());
                self::assertSame(AiRunIntent::RESERVED, $after[$id]->state);
                self::assertNull($after[$id]->reason);
                self::assertGreaterThan($updatedAt, $after[$id]->updated_at->toIso8601String());
            }
        });

        // The second pass reaches the due obligation while its original lease is still current.
        $second = $this->runWorker(['action' => 'lease'])['report'][$this->school];
        self::assertSame(['checked' => 1, 'confirmed' => 1, 'operator_needed' => 0], $second);
        self::assertCount(1, $this->calls('status'));
        self::assertCount(1, $this->calls('renew'));
        $this->scope(function () use ($due): void {
            $row = AiRunIntent::query()->where('ai_run_intents.school_id', $this->school)->whereKey($due)->sole();
            self::assertSame(AiRunIntent::RESERVED, $row->state);
            self::assertNull($row->reason);
            self::assertSame('confirmed', $row->lease_maintenance['outcome']);
        });
        self::assertSame([], $this->calls('capture'));
        self::assertSame([], $this->calls('release'));
        self::assertCount(1, $this->calls('provider'));
        file_put_contents($this->provider, 'success');
        $work->wait();
        self::assertTrue($work->isSuccessful(), $work->getErrorOutput());
        $this->assertOutsideIo();
    }

    public function test_mismatched_task_reservation_binding_requires_operator_without_owner_io(): void
    {
        $this->startProvider();
        $this->scope(fn () => AiRunIntent::query()->where('ai_run_intents.school_id', $this->school)->update(['reservation_id' => (string) Str::uuid7()]));
        $answer = $this->runWorker(['action' => 'lease']);
        self::assertSame(1, $answer['report'][$this->school]['operator_needed']);
        self::assertSame('lease_binding_mismatch', $this->intent()->reconcile_error);
        self::assertSame([], $this->calls('status'));
        self::assertSame([], $this->calls('renew'));
    }

    public function test_parked_reserve_intents_do_not_starve_a_lost_reply_and_keep_the_same_owner_reservation(): void
    {
        $school = SchoolRef::create()->id;
        $account = $this->commerce(['action' => 'seed', 'school' => $school])['account'];
        $scope = fn (callable $operation) => app(TenantContext::class)->runFor(new TenantKey('school', $school), $operation);
        $intent = $scope(fn () => app(RecordRunIntent::class)->execute($school, 'lesson_summary', 'school:'.$school, 100000));
        self::assertSame(AiRunIntent::UNKNOWN, $this->runWorker([
            'action' => 'reserve', 'school' => $school, 'intent' => $intent->id, 'lose_reserve_reply' => true,
        ])['state']);
        $before = $this->commerce(['action' => 'inspect', 'school' => $school, 'account' => $account, 'operation' => $intent->operation_id]);
        self::assertSame('reserved', $before['state']);
        self::assertSame('10.0000', $before['balance']);
        $held = $scope(function () use ($school, $intent): array {
            $rows = [];
            for ($i = 0; $i < 100; $i++) {
                $rows[] = ['id' => (string) Str::uuid7(), 'operation_id' => (string) Str::uuid7(), 'school_id' => $school,
                    'agent_code' => 'lesson_summary', 'account_ref' => 'school:'.$school, 'amount_minor' => 100000,
                    'state' => $i % 2 === 0 ? AiRunIntent::PENDING : AiRunIntent::UNKNOWN, 'attempts' => 5,
                    'reason' => 'operator_needed', 'created_at' => now()->subHour(), 'updated_at' => now()->subHour()];
            }
            AiRunIntent::query()->insert($rows);
            AiRunIntent::query()->where('ai_run_intents.school_id', $school)->whereKey($intent->id)
                ->update(['updated_at' => now()->subMinutes(2)]);

            return AiRunIntent::query()->where('ai_run_intents.school_id', $school)->where('reason', 'operator_needed')->orderBy('id')->get()->toArray();
        });
        self::assertSame(['retried' => 1, 'operator_needed' => 0], $this->runWorker(['action' => 'intents', 'school' => $school])['report']);
        $scope(function () use ($school, $intent, $held, $before): void {
            $fresh = AiRunIntent::query()->where('ai_run_intents.school_id', $school)->whereKey($intent->id)->sole();
            self::assertSame(AiRunIntent::RESERVED, $fresh->state);
            self::assertSame($intent->operation_id, $fresh->operation_id);
            self::assertSame($before['reservation'], $fresh->reservation_id);
            self::assertSame(2, $fresh->attempts);
            self::assertNull($fresh->task_id);
            self::assertNull($fresh->reason);
            self::assertSame($held, AiRunIntent::query()->where('ai_run_intents.school_id', $school)->where('reason', 'operator_needed')->orderBy('id')->get()->toArray());
            self::assertSame(0, AiTask::query()->where('ai_tasks.school_id', $school)->count());
            self::assertSame(0, AiRunExecution::query()->where('ai_run_executions.school_id', $school)->count());
        });
        self::assertSame(['retried' => 0, 'operator_needed' => 0], $this->runWorker(['action' => 'intents', 'school' => $school])['report']);
        $after = $this->commerce(['action' => 'inspect', 'school' => $school, 'account' => $account, 'operation' => $intent->operation_id]);
        self::assertSame($before, $after);
        self::assertSame([$intent->operation_id, $intent->operation_id], array_column($this->calls('reserve'), 'operation_id'));
        self::assertSame([100000, 100000], array_column($this->calls('reserve'), 'amount_minor'));
        foreach (['provider', 'status', 'renew', 'capture', 'release'] as $call) {
            self::assertSame([], $this->calls($call));
        }
        $this->assertOutsideIo();
    }

    public static function settlementBindingDrifts(): array
    {
        return ['worker capture amount' => ['settle', 'capture', 'amount_minor', false],
            'reconciler capture amount' => ['reconcile', 'capture', 'amount_minor', false],
            'worker release reservation' => ['settle', 'release', 'reservation_id', false],
            'reconciler release reservation' => ['reconcile', 'release', 'reservation_id', false],
            'confirmed local capture amount' => ['settle', 'capture', 'amount_minor', true],
            'confirmed reconciler capture amount' => ['reconcile', 'capture', 'amount_minor', true]];
    }

    #[DataProvider('settlementBindingDrifts')]
    public function test_settlement_binding_drift_is_held_before_owner_io_and_private_output(string $worker, string $action, string $field, bool $confirmed): void
    {
        if ($action === 'capture') {
            $this->readyBeforeSettlement($confirmed);
        }
        $before = $this->intent();
        $this->scope(fn () => AiRunIntent::query()->where('ai_run_intents.school_id', $this->school)->update([
            $field => $field === 'amount_minor' ? 50000 : (string) Str::uuid7(),
            'updated_at' => now()->subMinutes(2), 'reconcile_after' => now()->subMinute()]));
        $reply = $this->runWorker(['action' => $worker, 'settlement' => $action]);
        $owner = $this->commerce(['action' => 'inspect', 'account' => $this->account]);
        self::assertSame('operator_needed', $this->intent()->reason, json_encode($owner, JSON_THROW_ON_ERROR));
        self::assertSame('settlement_binding_mismatch', $this->intent()->reconcile_error);
        if ($worker === 'reconcile') {
            self::assertSame(1, $reply['report']['payments']['operator_needed']);
        }
        self::assertFalse($this->intent()->reconcile_enabled);
        self::assertSame($before->state, $this->intent()->state);
        self::assertSame($before->settlement_operation_id, $this->intent()->settlement_operation_id);
        self::assertSame($confirmed ? 'captured' : 'reserved', $owner['state']);
        self::assertSame($confirmed ? '0.0000' : '10.0000', $owner['balance']);
        self::assertSame($confirmed ? 1 : 0, $owner['captures']);
        self::assertSame($action === 'capture' ? 'result_ready' : 'queued', $this->execution()->state);
        $this->scope(fn () => self::assertNull(app(AgentTaskReader::class)->output($before->task_id)));
        $this->runWorker(['action' => 'reconcile']);
        $this->runWorker(['action' => 'work']);
        self::assertCount($confirmed ? 1 : 0, $this->calls('capture'));
        self::assertSame([], $this->calls('release'));
        self::assertSame([], $this->calls('status'));
        self::assertCount($action === 'capture' ? 1 : 0, $this->calls('provider'));
        $this->assertOutsideIo();
    }

    public function test_binding_drift_after_terminal_capture_blocks_read_without_recapture(): void
    {
        $process = $this->startProvider();
        file_put_contents($this->provider, 'success');
        $process->wait();
        self::assertTrue($process->isSuccessful(), $process->getErrorOutput());
        $before = $this->intent();
        $this->scope(function () use ($before): void {
            self::assertNotNull(app(AgentTaskReader::class)->output($before->task_id));
            AiRunIntent::query()->where('ai_run_intents.school_id', $this->school)->update(['amount_minor' => 50000]);
            self::assertNull(app(AgentTaskReader::class)->output($before->task_id));
            self::assertFalse(app(AgentTaskReader::class)->isAttested($before->task_id));
            AiRunIntent::query()->where('ai_run_intents.school_id', $this->school)->update(['amount_minor' => $before->amount_minor]);
            self::assertNotNull(app(AgentTaskReader::class)->output($before->task_id));
        });
        self::assertSame($before->settlement_operation_id, $this->intent()->settlement_operation_id);
        self::assertCount(1, $this->calls('capture'));
        self::assertCount(1, $this->calls('provider'));
        self::assertSame([], $this->calls('release'));
        self::assertSame(1, $this->commerce(['action' => 'inspect', 'account' => $this->account])['captures']);
    }

    public function test_provider_dispatch_rejects_a_changed_intent_quote_and_retains_the_owner_hold(): void
    {
        $this->scope(fn () => AiRunIntent::query()->where('ai_run_intents.school_id', $this->school)->update(['amount_minor' => 50000]));
        file_put_contents($this->provider, 'success');
        $this->runWorker(['action' => 'work']);
        self::assertSame([], $this->calls('provider'));
        self::assertSame([], $this->calls('capture'));
        self::assertSame('uncertain', $this->execution()->state);
        $this->runWorker(['action' => 'reconcile', 'now' => now()->addMinutes(2)->toIso8601String()]);
        self::assertSame('operator_needed', $this->intent()->reason);
        self::assertSame('settlement_binding_mismatch', $this->intent()->reconcile_error);
        self::assertSame('reserved', $this->commerce(['action' => 'inspect', 'account' => $this->account])['state']);
        self::assertSame([], $this->calls('status'));
        self::assertSame([], $this->calls('release'));
    }

    private function readyBeforeSettlement(bool $confirmed): void
    {
        $process = $this->startProvider([$confirmed ? 'kill_after_confirmation_commit' : 'kill_after_result_commit' => true]);
        file_put_contents($this->provider, 'success');
        try {
            $process->wait();
        } catch (ProcessSignaledException) {
            // Exact committed provider result or owner confirmation boundary, before local settlement/finalization.
        }
        self::assertTrue($process->hasBeenSignaled());
        self::assertSame(SIGKILL, $process->getTermSignal());
        self::assertSame('result_ready', $this->execution()->state);
        self::assertSame($confirmed ? 'confirmed' : null, $this->intent()->settlement_outcome);
    }

    private function startProvider(array $extra = []): Process
    {
        $process = $this->worker(['action' => 'work'] + $extra);
        $process->start();
        $this->waitFor($this->provider.'.entered');

        return $process;
    }

    private function worker(array $input, string $service = 'ai'): Process
    {
        $root = dirname(__DIR__, 6);
        $runtimeApps = json_decode(getenv('EDUFY_TEST_RUNTIME_APPS'), true, flags: JSON_THROW_ON_ERROR);
        $runtime = $service === 'ai'
            ? ['username' => getenv('EDUFY_TEST_OWNER_RUNTIME'), 'password' => getenv('EDUFY_TEST_OWNER_PASSWORD'), 'database_owner' => $runtimeApps['commerce']['database_owner']]
            : $runtimeApps[$service];
        $env = array_replace(getenv(), ['EDUFY_TEST_PROVIDERS' => '', 'EDUFY_TEST_APP' => $root.'/apps/'.$service,
            'DB_USERNAME' => $runtime['username'], 'DB_PASSWORD' => $runtime['password'], 'DB_SCHEMA' => $service,
            'EDUFY_TEST_DB_OWNER' => $runtime['database_owner'], 'EDUFY_TEST_DATABASE' => 'guarded']);
        if (isset($input['platform_url'])) {
            $env['AI_PLATFORM_URL'] = $input['platform_url'];
            $env['AI_PLATFORM_ACK_DIRECTORY_CREDENTIAL'] = $input['platform_secret'];
        }
        $script = $service === 'ai' ? '/modules/ai/AiCore/tests/Fixtures/run-lease.php' : '/modules/commerce/Billing/tests/Fixtures/ai-lease.php';
        $input += ['school' => $this->school, 'execution' => $this->execution, 'url' => $this->url, 'secret' => $this->secret,
            'trace' => $this->trace, 'provider' => $this->provider];
        $process = new Process([PHP_BINARY, $root.$script, json_encode($input, JSON_THROW_ON_ERROR)], $root, $env);
        $process->setTimeout(30);
        $this->processes[] = $process;

        return $process;
    }

    private function runWorker(array $input): array
    {
        $process = $this->worker($input);
        $process->mustRun();
        try {
            return json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
        } catch (\JsonException $error) {
            throw new \RuntimeException('AI worker returned invalid JSON: '.$process->getOutput().$process->getErrorOutput(), previous: $error);
        }
    }

    private function commerce(array $input): array
    {
        return $this->owners->run('commerce', 'modules/commerce/Billing/tests/Fixtures/ai-lease.php', $input + ['school' => $this->school]);
    }

    private function scope(callable $callback): mixed
    {
        return app(TenantContext::class)->runFor(new TenantKey('school', $this->school), $callback);
    }

    private function intent(): AiRunIntent
    {
        return $this->scope(fn () => AiRunIntent::query()->where('ai_run_intents.school_id', $this->school)->sole());
    }

    private function execution(): AiRunExecution
    {
        return $this->scope(fn () => AiRunExecution::query()->where('ai_run_executions.school_id', $this->school)->whereKey($this->execution)->sole());
    }

    /**
     * Committed copies of the running obligation, each with a retained renewal command scheduled for later and an
     * older rotation timestamp than the due one; none exists at Commerce, so any owner call about them would fail loudly.
     *
     * @return array<string, array<string, mixed>> intent id => saved renewal state
     */
    private function futureScheduledObligations(string $due, int $count): array
    {
        $states = [];
        $this->scope(function () use ($due, $count, &$states): void {
            $template = AiRunIntent::query()->where('ai_run_intents.school_id', $this->school)->whereKey($due)->sole();
            $task = AiTask::query()->whereKey($template->task_id)->sole();
            $execution = AiRunExecution::query()->where('ai_run_executions.school_id', $this->school)->where('task_id', $task->id)->sole();
            for ($i = 0; $i < $count; $i++) {
                $operation = (string) Str::uuid7();
                $reservation = (string) Str::uuid7();
                $pending = $i % 2 === 1;
                $copy = AiTask::factory()->create(['school_id' => $this->school, 'agent_id' => $task->agent_id, 'agent_code' => $task->agent_code,
                    'status' => AiTaskStatus::Running, 'credits_cost' => $task->credits_cost, 'reservation_id' => $reservation,
                    'operation_id' => $operation, 'request_hash' => $task->request_hash]);
                $run = (new AiRunExecution)->forceFill(['school_id' => $this->school, 'task_id' => $copy->id, 'agent_code' => $copy->agent_code,
                    'prompt' => $execution->prompt, 'state' => AiRunExecution::RUNNING, 'started_at' => $execution->started_at]);
                $run->save();
                $state = ['operation_id' => (string) Str::uuid7(), 'baseline' => now()->addMinutes(15)->toIso8601String(),
                    'lease_seconds' => 900, 'attempts' => 1, 'recoveries' => 1, 'token' => $pending ? (string) Str::uuid7() : null,
                    'outcome' => $pending ? 'pending' : 'confirmed', 'error' => null, 'after' => now()->addMinutes(12)->toIso8601String()];
                $intent = (new AiRunIntent)->forceFill(['school_id' => $this->school, 'operation_id' => $operation, 'task_id' => $copy->id,
                    'agent_code' => $copy->agent_code, 'account_ref' => $template->account_ref, 'amount_minor' => $template->amount_minor,
                    'consent_ref' => $template->consent_ref, 'data_ref' => $template->data_ref, 'state' => AiRunIntent::RESERVED,
                    'reservation_id' => $reservation, 'lease_expires_at' => now()->addMinutes(15), 'lease_maintenance' => $state,
                    'created_at' => now()->subMinutes(10), 'updated_at' => now()->subMinutes(10)]);
                $intent->save();
                $states[$intent->id] = $state;
            }
        });

        return $states;
    }

    private function leaseUntil(string $until): void
    {
        $this->commerce(['action' => 'lease', 'reservation' => $this->intent()->reservation_id, 'until' => $until]);
        $this->scope(fn () => AiRunIntent::query()->where('ai_run_intents.school_id', $this->school)->update(['lease_expires_at' => $until]));
    }

    private function dueLease(): void
    {
        $this->scope(function (): void {
            $intent = $this->intent();
            if ($intent->lease_maintenance !== null) {
                AiRunIntent::query()->where('ai_run_intents.school_id', $this->school)->whereKey($intent->id)
                    ->update(['lease_maintenance' => json_encode(array_replace($intent->lease_maintenance, ['after' => now()->subMinute()->toIso8601String()]), JSON_THROW_ON_ERROR)]);
            }
        });
    }

    private function competingDebits(): void
    {
        $barrier = $this->provider.'.debits';
        $workers = [];
        foreach (['reserve', 'refund', 'debit', 'reset'] as $kind) {
            $workers[$kind] = $this->worker(['action' => 'compete', 'kind' => $kind, 'account' => $this->account, 'barrier' => $barrier], 'commerce');
            $workers[$kind]->start();
        }
        $deadline = microtime(true) + 10;
        while (count(glob($barrier.'.*')) < 4) {
            microtime(true) < $deadline || self::fail('Competing Commerce workers did not reach the barrier.');
            usleep(10_000);
        }
        touch($barrier);
        foreach ($workers as $kind => $process) {
            $process->wait();
            self::assertTrue($process->isSuccessful(), $process->getErrorOutput());
            $result = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
            self::assertSame('commerce_runtime', $result['login']);
            self::assertSame($kind === 'reset' ? 'applied' : 'denied', $result['outcome']);
        }
    }

    private function calls(string $name): array
    {
        $entries = is_file($this->trace) ? array_map(fn ($line) => json_decode($line, true, flags: JSON_THROW_ON_ERROR), file($this->trace, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES)) : [];

        return array_values(array_filter($entries, fn ($row): bool => $row['call'] === $name));
    }

    private function assertOutsideIo(): void
    {
        foreach (['provider', 'status', 'renew', 'capture', 'release', 'reserve'] as $name) {
            foreach ($this->calls($name) as $entry) {
                self::assertSame(0, $entry['transaction_level']);
                self::assertSame('ai_runtime', $entry['login']);
            }
        }
    }

    private function waitFor(string $file): void
    {
        $deadline = microtime(true) + 10;
        while (! is_file($file)) {
            $process = $this->processes[array_key_last($this->processes)];
            if (! $process->isRunning()) {
                self::fail('Worker stopped before its barrier: '.$process->getOutput().$process->getErrorOutput());
            }
            microtime(true) < $deadline || self::fail('Named provider/transport did not reach its barrier.');
            usleep(10_000);
        }
    }
}
