<?php

declare(strict_types=1);

namespace Moderation\Tests\Feature\Boundary;

use Edufy\Kernel\Audit\AuditPort;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Testing\CommittedDatabase;
use Edufy\Testing\OwnerRuntimeFixture;
use Edufy\Testing\ServiceTestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;
use Mockery;
use Moderation\Application\Boundary\BoundaryRejected;
use Moderation\Application\Boundary\PrescreenDecisions;
use Moderation\Application\Ports\Ai\AgentRunHandle;
use Moderation\Application\Ports\Ai\AgentRunner;
use Moderation\Application\Ports\Ai\AgentRunRequest;
use Moderation\Application\Ports\Ai\AgentTaskReader;
use Moderation\Application\Ports\Ai\CrisisDetectionParser;
use Moderation\Application\Ports\Ai\CrisisDetectionResult;
use Moderation\Application\Ports\Ai\CrisisReporter;
use Moderation\Application\Ports\Commerce\EntitlementPort;
use Moderation\Application\Ports\Platform\AuditReadFeed;
use Moderation\Application\Prescreen\PrescreenAdapter;
use Moderation\Application\Prescreen\PrescreenVerdictExtractor;
use Moderation\Contracts\PrescreenGate;
use Moderation\Domain\Models\HeldContent;
use Moderation\Domain\Models\PrescreenVerdict;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use RuntimeException;
use Symfony\Component\Process\Process;

/** Real moderation_runtime SQL; Commerce/AI callbacks are named doubles, not production provider acceptance. */
#[Group('k1-real')]
final class PrescreenIoBoundaryTest extends ServiceTestCase
{
    use CommittedDatabase;

    private string $school;

    protected function setUp(): void
    {
        parent::setUp();
        $this->school = (string) Str::uuid7();
        OwnerRuntimeFixture::connect();
    }

    protected function tearDown(): void
    {
        OwnerRuntimeFixture::restore();
        parent::tearDown();
    }

    public function test_real_runtime_unavailable_provider_keeps_unknown_age_in_atomic_human_custody(): void
    {
        self::assertSame('moderation_runtime', DB::selectOne('SELECT session_user AS login')->login);
        self::assertSame(0, DB::transactionLevel());
        $request = $this->input(['age_band' => 'unknown', 'minor_surface' => false]);
        $first = $this->request($request);
        self::assertSame(['held', false, true], [$first['verdict'], $first['complete'], $first['current']]);
        self::assertSame($first, $this->request($request));
        $this->scope(function () use ($first): void {
            self::assertSame(1, HeldContent::query()->count());
            self::assertTrue(HeldContent::query()->findOrFail($first['held_id'])->minor_surface);
            self::assertSame($first['prescreen_id'], HeldContent::query()->findOrFail($first['held_id'])->request_id);
        });
        self::assertSame(1, $this->alerts());
        self::assertSame(1, $this->audits());
    }

    public function test_entitlement_and_agent_run_outside_sql_and_redaction_replays_from_durable_outcome(): void
    {
        $calls = 0;
        $this->agent(function (AgentRunRequest $request) use (&$calls): AgentRunHandle {
            $calls++;
            self::assertSame(0, DB::transactionLevel());
            $intent = PrescreenVerdict::query()->findOrFail($request->subjectId);
            self::assertSame('started', $intent->preparation);
            $id = (string) Str::uuid7();
            app(PrescreenVerdictExtractor::class)->remember($id, ['verdict' => 'allow', 'content_out' => 'clean']);

            return new AgentRunHandle($id, 'completed');
        });
        $first = $this->request($this->input());
        self::assertSame(['allowed', 'clean'], [$first['verdict'], $first['content_out']]);
        self::assertSame($first, $this->request($this->input()));
        self::assertSame(1, $calls);
    }

    public function test_status_omits_rewritten_content_while_owner_request_and_replay_return_it_exactly(): void
    {
        $this->agent(function (AgentRunRequest $request): AgentRunHandle {
            $id = (string) Str::uuid7();
            app(PrescreenVerdictExtractor::class)->remember($id, ['verdict' => 'allow', 'content_out' => 'clean']);

            return new AgentRunHandle($id, 'completed');
        });
        $first = $this->request($this->input());
        self::assertSame('clean', $first['content_out']);
        $status = $this->scope(fn () => app(PrescreenDecisions::class)->status($first['prescreen_id']));
        self::assertSame(array_diff_key($first, ['content_out' => true]), $status);
        self::assertSame($first, $this->request($this->input()));
        $stored = $this->scope(fn () => PrescreenVerdict::query()->findOrFail($first['prescreen_id']));
        self::assertSame('clean', $stored->prepared_outcome['content_out']);
    }

    public function test_ambient_transaction_refuses_before_entitlement_gate_or_intent(): void
    {
        $gate = Mockery::mock(PrescreenGate::class);
        $gate->shouldNotReceive('screen');
        $this->app->instance(PrescreenGate::class, $gate);
        DB::beginTransaction();
        try {
            $this->request($this->input());
            self::fail('Caller transaction must be refused.');
        } catch (LogicException $error) {
            self::assertStringContainsString('no caller transaction', $error->getMessage());
        } finally {
            DB::rollBack();
        }
        self::assertSame(0, $this->scope(fn () => PrescreenVerdict::query()->count()));
        $entitlement = Mockery::mock(EntitlementPort::class);
        $entitlement->shouldNotReceive('isAgentEnabled');
        $this->app->instance(EntitlementPort::class, $entitlement);
        DB::beginTransaction();
        try {
            app(PrescreenAdapter::class)->screen([
                'school_id' => $this->school, 'age_band' => 'teen', 'body' => 'x',
            ]);
            self::fail('Direct adapter must refuse the caller transaction.');
        } catch (LogicException $error) {
            self::assertStringContainsString('no caller transaction', $error->getMessage());
        } finally {
            DB::rollBack();
        }
    }

    public function test_new_revision_during_io_prevents_old_publication_and_stale_replay(): void
    {
        $calls = 0;
        // Different body keeps the nested higher revision from recursing.
        $this->gate(function (array $request) use (&$calls): array {
            $calls++;
            if ($request['body'] === 'body') {
                $this->request($this->input(['object_revision' => 2, 'snapshot' => ['body' => 'new'], 'content_hash' => hash('sha256', 'new')]));
            }

            return ['state' => 'published'];
        });
        $this->rejected(fn () => $this->request($this->input()), BoundaryRejected::STALE);
        $this->rejected(fn () => $this->request($this->input()), BoundaryRejected::STALE);
        self::assertSame(2, $calls);
        $this->scope(function (): void {
            self::assertSame('prepared', PrescreenVerdict::query()->where('object_revision', 1)->firstOrFail()->preparation);
            self::assertSame(1, PrescreenVerdict::query()->where('status', 'active')->count());
        });
    }

    /** @return array<string, array{string, mixed}> */
    public static function changedBindings(): array
    {
        return [
            'hash' => ['content_hash', str_repeat('a', 64)],
            'policy' => ['policy_version', 2],
            'revision' => ['object_revision', 2],
            'owner' => ['owner', 'school'],
            'object' => ['object_id', 'other-object'],
            'type' => ['object_type', 'other_type'],
        ];
    }

    #[DataProvider('changedBindings')]
    public function test_local_binding_is_revalidated_after_preparation(string $column, mixed $value): void
    {
        $this->gate(function () use ($column, $value): array {
            PrescreenVerdict::query()->update([$column => $value]);

            return ['state' => 'published'];
        });
        try {
            $this->request($this->input());
            self::fail('Changed local binding must not publish.');
        } catch (BoundaryRejected) {
            self::assertSame(0, $this->scope(fn () => PrescreenVerdict::query()->where('status', 'active')->count()));
        }
    }

    public function test_exact_request_binding_rejects_changed_school_source_age_and_policy_before_io(): void
    {
        $calls = 0;
        $this->gate(function () use (&$calls): array {
            $calls++;

            return ['state' => 'published'];
        });
        $this->request($this->input());
        foreach ([['age_band' => 'adult'], ['surface' => 'club'], ['minor_surface' => false]] as $change) {
            $this->rejected(fn () => $this->request($this->input($change)), BoundaryRejected::CONFLICT);
        }
        $this->rejected(fn () => $this->request($this->input(['policy_version' => 2])), BoundaryRejected::STALE);
        $this->rejected(fn () => $this->request($this->input(['owner' => 'school'])), BoundaryRejected::FORBIDDEN);
        $file = $this->input(['files_ref' => ['file_id' => (string) Str::uuid7(), 'version' => 1]]);
        unset($file['snapshot']);
        $this->rejected(fn () => $this->request($file), BoundaryRejected::CONFLICT);
        $otherSchool = (string) Str::uuid7();
        $this->rejected(fn () => $this->request($this->input(['school_id' => $otherSchool])), BoundaryRejected::FORBIDDEN);
        $this->rejected(fn () => $this->scope(fn () => app(PrescreenDecisions::class)->request('community',
            $this->input(['school_id' => $otherSchool])), $otherSchool), BoundaryRejected::CONFLICT);
        self::assertSame(1, $calls);
    }

    public function test_files_reference_is_held_locally_and_binds_exact_file_version_without_gate_io(): void
    {
        $gate = Mockery::mock(PrescreenGate::class);
        $gate->shouldNotReceive('screen');
        $this->app->instance(PrescreenGate::class, $gate);
        $input = $this->input(['files_ref' => ['file_id' => (string) Str::uuid7(), 'version' => 1]]);
        unset($input['snapshot']);
        $first = $this->request($input);
        self::assertSame($first, $this->request($input));
        $input['files_ref']['version'] = 2;
        $this->rejected(fn () => $this->request($input), BoundaryRejected::CONFLICT);
        self::assertSame(1, $this->alerts());
    }

    public function test_platform_objects_hold_without_entitlement_and_adult_fallback_keeps_existing_alert_policy(): void
    {
        $gate = Mockery::mock(PrescreenGate::class);
        $gate->shouldNotReceive('screen');
        $this->app->instance(PrescreenGate::class, $gate);
        $view = app(TenantContext::class)->runFor(TenantKey::platform(), fn () => app(PrescreenDecisions::class)->request('community',
            $this->input(['school_id' => null, 'surface' => 'platform_announcements'])));
        self::assertSame(['held', false, true], [$view['verdict'], $view['complete'], $view['current']]);
        self::assertSame(1, $this->alerts());
        $this->app->forgetInstance(PrescreenGate::class);
        $adult = $this->request($this->input(['object_id' => 'adult', 'age_band' => 'adult', 'minor_surface' => false]));
        self::assertSame('held', $adult['verdict']);
        self::assertSame(1, $this->alerts());
    }

    public function test_commit_failure_retains_prepared_intent_and_retries_atomic_held_audit_outbox_without_remote_io(): void
    {
        $calls = 0;
        $this->agent(function () use (&$calls): AgentRunHandle {
            $calls++;
            self::assertSame(0, DB::transactionLevel());
            $task = (string) Str::uuid7();
            app(PrescreenVerdictExtractor::class)->remember($task, ['verdict' => 'hold']);

            return new AgentRunHandle($task, 'completed');
        });
        $realAudit = app(AuditPort::class);
        $audit = Mockery::mock(AuditPort::class);
        $audit->shouldReceive('write')->once()->andThrow(new RuntimeException('commit audit failure'));
        $this->app->instance(AuditPort::class, $audit);
        try {
            $this->request($this->input());
            self::fail('Injected local commit failure must roll back.');
        } catch (RuntimeException $error) {
            self::assertSame('commit audit failure', $error->getMessage());
        }
        $this->scope(function (): void {
            $intent = PrescreenVerdict::query()->firstOrFail();
            self::assertSame(['prepared', 'preparing', 'held'], [$intent->preparation, $intent->status, $intent->prepared_outcome['verdict']]);
            self::assertSame(0, HeldContent::query()->count());
        });
        self::assertSame(0, $this->alerts());
        self::assertSame(0, $this->audits());
        $this->app->instance(AuditPort::class, $realAudit);
        $first = $this->request($this->input());
        self::assertSame($first, $this->request($this->input()));
        self::assertSame(1, $calls);
        self::assertSame(1, $this->scope(fn () => HeldContent::query()->count()));
        self::assertSame(1, $this->alerts());
        self::assertSame(1, $this->audits());
    }

    public function test_unfinished_attempt_retains_identity_and_does_not_retry_an_ambiguous_remote_effect(): void
    {
        $calls = 0;
        $this->gate(function () use (&$calls): array {
            $calls++;
            throw new RuntimeException('Response lost after side effect');
        });
        try {
            $this->request($this->input());
            self::fail('Lost response must not yield a verdict.');
        } catch (RuntimeException $error) {
            self::assertSame('Response lost after side effect', $error->getMessage());
        }
        try {
            $this->request($this->input());
            self::fail('An ambiguous attempt cannot be redispatched.');
        } catch (CapabilityUnavailable $error) {
            self::assertStringContainsString('prescreen_attempt_in_progress_or_unknown', $error->getMessage());
        }
        self::assertSame(1, $calls);
        self::assertSame('started', $this->scope(fn () => PrescreenVerdict::query()->firstOrFail()->preparation));
    }

    public function test_delayed_owner_leaves_row_and_object_locks_free_and_two_process_replay_dispatches_once(): void
    {
        $prefix = storage_path('prescreen-'.Str::uuid7());
        $first = $this->worker($prefix, 'wait');
        try {
            $this->awaitFile($prefix.'.ready', $first);
            $this->scope(function (): void {
                DB::transaction(function (): void {
                    // A separate process is waiting in Commerce, while this process
                    // can lock both the durable row and the owning object immediately.
                    DB::statement("SET LOCAL lock_timeout = '500ms'");
                    PrescreenVerdict::query()->lock('FOR UPDATE NOWAIT')->firstOrFail();
                    DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', [
                        'moderation.prescreen:'.json_encode(['community', 'post', 'post-io'], JSON_THROW_ON_ERROR),
                    ]);
                });
            });
            $second = $this->worker($prefix, 'retry');
            $second->wait();
            self::assertSame(0, $second->getExitCode(), $second->getErrorOutput());
            self::assertSame('unavailable', json_decode($second->getOutput(), true, flags: JSON_THROW_ON_ERROR)['result']);
            touch($prefix.'.release');
            $first->wait();
            self::assertSame(0, $first->getExitCode(), $first->getErrorOutput());
            $accepted = json_decode($first->getOutput(), true, flags: JSON_THROW_ON_ERROR);
            self::assertSame(['moderation_runtime', 'allowed'], [$accepted['login'], $accepted['view']['verdict']]);
            $replay = $this->worker($prefix, 'retry');
            $replay->wait();
            self::assertSame(0, $replay->getExitCode(), $replay->getErrorOutput());
            self::assertSame($accepted['view'], json_decode($replay->getOutput(), true, flags: JSON_THROW_ON_ERROR)['view']);
            self::assertSame("dispatch\n", file_get_contents($prefix.'.effects'));
        } finally {
            touch($prefix.'.release');
            $first->stop();
        }
    }

    public function test_process_loss_after_remote_mutation_leaves_custody_and_never_redispatches(): void
    {
        $prefix = storage_path('prescreen-'.Str::uuid7());
        $first = $this->worker($prefix, 'lost');
        $first->wait();
        self::assertSame(0, $first->getExitCode(), $first->getErrorOutput());
        self::assertSame('', $first->getOutput());
        $second = $this->worker($prefix, 'retry');
        $second->wait();
        self::assertSame(0, $second->getExitCode(), $second->getErrorOutput());
        self::assertSame('unavailable', json_decode($second->getOutput(), true, flags: JSON_THROW_ON_ERROR)['result']);
        self::assertSame("dispatch\n", file_get_contents($prefix.'.effects'));
        self::assertSame('started', $this->scope(fn () => PrescreenVerdict::query()->firstOrFail()->preparation));
    }

    public function test_crisis_collaborators_run_outside_sql_on_the_existing_local_adapter_path(): void
    {
        $entitlement = Mockery::mock(EntitlementPort::class);
        $entitlement->shouldReceive('isAgentEnabled')->once()->andReturnUsing(function (): bool {
            self::assertSame(0, DB::transactionLevel());

            return true;
        });
        $this->app->instance(EntitlementPort::class, $entitlement);
        $runner = Mockery::mock(AgentRunner::class);
        $runner->shouldReceive('run')->twice()->andReturnUsing(function (AgentRunRequest $request): AgentRunHandle {
            self::assertSame(0, DB::transactionLevel());
            $id = (string) Str::uuid7();
            if ($request->agentCode === 'moderation') {
                app(PrescreenVerdictExtractor::class)->remember($id, ['verdict' => 'hold', 'labels' => ['crisis_risk']]);
            }

            return new AgentRunHandle($id, 'completed');
        });
        $this->app->instance(AgentRunner::class, $runner);
        $tasks = Mockery::mock(AgentTaskReader::class);
        $tasks->shouldReceive('output')->once()->andReturnUsing(function (): array {
            self::assertSame(0, DB::transactionLevel());

            return ['detected' => true];
        });
        $this->app->instance(AgentTaskReader::class, $tasks);
        $parser = Mockery::mock(CrisisDetectionParser::class);
        $parser->shouldReceive('parse')->once()->andReturnUsing(function (): CrisisDetectionResult {
            self::assertSame(0, DB::transactionLevel());

            return new CrisisDetectionResult(true, 'danger', 0.9, 'fragment');
        });
        $this->app->instance(CrisisDetectionParser::class, $parser);
        $reporter = Mockery::mock(CrisisReporter::class);
        $reporter->shouldReceive('report')->once()->andReturnUsing(function (): string {
            self::assertSame(0, DB::transactionLevel());

            return (string) Str::uuid7();
        });
        $this->app->instance(CrisisReporter::class, $reporter);
        $result = $this->scope(fn () => app(PrescreenAdapter::class)->screen([
            'school_id' => $this->school, 'body' => 'body', 'age_band' => 'unknown',
            'surface' => 'school_community', 'student_id' => (string) Str::uuid7(), 'request_id' => (string) Str::uuid7(),
        ]));
        self::assertSame('held', $result['state']);
    }

    public function test_frozen_boundary_without_student_retains_crisis_failure_outbox_and_does_not_repeat_the_fork(): void
    {
        $this->agent(function (): AgentRunHandle {
            $id = (string) Str::uuid7();
            app(PrescreenVerdictExtractor::class)->remember($id, ['verdict' => 'hold', 'labels' => ['crisis_risk']]);

            return new AgentRunHandle($id, 'completed');
        });
        $first = $this->request($this->input());
        self::assertSame($first, $this->request($this->input()));
        self::assertSame(1, DB::table('carrier_outbox')->where('name', 'moderation.crisis.fork_failed')->count());
        self::assertSame(1, $this->alerts());
    }

    /** @param callable(AgentRunRequest): AgentRunHandle $run */
    private function agent(callable $run): void
    {
        $entitlement = Mockery::mock(EntitlementPort::class);
        $entitlement->shouldReceive('isAgentEnabled')->once()->andReturnUsing(function (): bool {
            self::assertSame(0, DB::transactionLevel());

            return true;
        });
        $this->app->instance(EntitlementPort::class, $entitlement);
        $runner = Mockery::mock(AgentRunner::class);
        $runner->shouldReceive('run')->once()->andReturnUsing($run);
        $this->app->instance(AgentRunner::class, $runner);
    }

    /** @param callable(array<string, mixed>): array<string, mixed> $screen */
    private function gate(callable $screen): void
    {
        $gate = Mockery::mock(PrescreenGate::class);
        $gate->shouldReceive('screen')->andReturnUsing(function (array $request) use ($screen): array {
            self::assertSame(0, DB::transactionLevel());

            return $screen($request);
        });
        $this->app->instance(PrescreenGate::class, $gate);
    }

    /** @param array<string, mixed> $changes
     * @return array<string, mixed>
     */
    private function input(array $changes = []): array
    {
        return array_replace([
            'owner' => 'community', 'object_type' => 'post', 'object_id' => 'post-io', 'object_revision' => 1,
            'content_hash' => hash('sha256', 'body'), 'snapshot' => ['body' => 'body'],
            'age_band' => 'teen', 'surface' => 'school_community', 'minor_surface' => true, 'school_id' => $this->school,
        ], $changes);
    }

    private function scope(callable $operation, ?string $school = null): mixed
    {
        return app(TenantContext::class)->runFor(new TenantKey('school', $school ?? $this->school), $operation);
    }

    private function request(array $request): array
    {
        return $this->scope(fn () => app(PrescreenDecisions::class)->request('community', $request));
    }

    private function rejected(callable $operation, string $reason): void
    {
        try {
            $operation();
            self::fail('Expected boundary rejection: '.$reason);
        } catch (BoundaryRejected $error) {
            self::assertSame($reason, $error->reason);
        }
    }

    private function alerts(): int
    {
        return DB::table('carrier_outbox')->where('name', 'moderation.provider.unconfigured')->count();
    }

    private function audits(): int
    {
        return $this->scope(fn () => count(app(AuditReadFeed::class)->forAction('moderation.prescreen.committed')));
    }

    private function worker(string $prefix, string $mode): Process
    {
        $process = new Process([PHP_BINARY, dirname(__DIR__, 2).'/Fixtures/prescreen-worker.php',
            json_encode(['prefix' => $prefix, 'mode' => $mode, 'request' => $this->input()], JSON_THROW_ON_ERROR)]);
        $process->setTimeout(20);
        $process->start();

        return $process;
    }

    private function awaitFile(string $path, Process $process): void
    {
        $deadline = microtime(true) + 10;
        while (! is_file($path)) {
            if (! $process->isRunning() || microtime(true) > $deadline) {
                self::fail('Prescreen owner barrier failed: '.$process->getErrorOutput().$process->getOutput());
            }
            usleep(10_000);
        }
    }
}
