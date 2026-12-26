<?php

declare(strict_types=1);

namespace AiCore\Tests\Unit;

use AiCore\AiCoreServiceProvider;
use AiCore\Application\Cost\LeafCostLedgerService;
use AiCore\Application\Ports\Commerce\CommerceReservations;
use AiCore\Application\Ports\Commerce\ReservationAnswer;
use AiCore\Application\Ports\ControLLM\MeteredQuotaDebitPort;
use AiCore\Application\Ports\ControLLM\ReceiptAttestorPort;
use AiCore\Application\Ports\ControLLM\ReservationCoordinatorPort;
use AiCore\Application\Run\AiTaskRunWriter;
use AiCore\Application\Run\ReconcileRunPayments;
use AiCore\Application\Run\ReserveRunIntent;
use AiCore\Application\Run\RunPaymentGuard;
use AiCore\Application\Run\SettleRunExecution;
use AiCore\Contracts\Run\PaymentGuardPort;
use AiCore\Domain\Models\AiRunExecution;
use AiCore\Domain\Models\AiRunIntent;
use AiCore\Domain\Models\AiTask;
use AiCore\Infrastructure\ControLLM\EdufyTarifflerQuotaDebitAdapter;
use AiCore\Infrastructure\ControLLM\ProviderReceiptAttestor;
use AiCore\Infrastructure\Run\UnmeteredPaymentGuard;
use Edufy\Kernel\StateMachine\StateMachinePort;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Wire\Client\WireResult;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Facade;
use LogicException;
use PHPUnit\Framework\TestCase;

final class RunPaymentGuardEightInvariantsTest extends TestCase
{
    private const SCHOOL = '11111111-1111-4111-8111-111111111111';

    private RunPaymentGuard $guard;

    private SettleRunExecution $settle;

    private AiTask $task;

    private AiRunIntent $intent;

    private AiRunExecution $execution;

    private Container $previous;

    private mixed $resolver;

    private mixed $facades;

    protected function setUp(): void
    {
        $this->previous = Container::getInstance();
        $this->resolver = Model::getConnectionResolver();
        $this->facades = Facade::getFacadeApplication();
        $app = new class extends Container
        {
            public function bootstrapPath(string $file): string
            {
                return dirname(__DIR__, 5).'/apps/ai/bootstrap/'.$file;
            }
        };
        Container::setInstance($app);
        $app->instance('config', new Repository(['aicore' => ['llm' => ['driver' => 'text']]]));
        $tenant = $this->createStub(TenantContext::class);
        $tenant->method('key')->willReturn(new TenantKey('school', self::SCHOOL));
        $app->instance(TenantContext::class, $tenant);
        $capsule = new Manager($app);
        $capsule->addConnection(['driver' => 'sqlite', 'database' => ':memory:', 'foreign_key_constraints' => true]);
        $capsule->bootEloquent();
        $app->instance('db', $capsule->getDatabaseManager());
        Facade::setFacadeApplication($app);
        Facade::clearResolvedInstance('db');
        $app->instance(LeafCostLedgerService::class, new LeafCostLedgerService(DB::connection()));
        DB::unprepared(<<<'SQL'
            CREATE TABLE ai_tasks (id TEXT PRIMARY KEY, school_id TEXT, reservation_id TEXT, agent_code TEXT,
                task_revision INTEGER, credits_cost TEXT, status TEXT, pricing_decision TEXT, model TEXT, tokens_in INTEGER,
                tokens_out INTEGER, latency_ms INTEGER, updated_at TEXT);
            CREATE TABLE ai_task_payloads (ai_task_id TEXT, output TEXT, created_at TEXT);
            CREATE TABLE ai_run_executions (id TEXT PRIMARY KEY, task_id TEXT, school_id TEXT, agent_code TEXT,
                prompt TEXT, state TEXT, result TEXT, started_at TEXT, updated_at TEXT, provider_attempt TEXT,
                attempt_dispatched INTEGER, provider_reservation_id TEXT, physical_call_id TEXT, dispatch_fence INTEGER,
                dispatch_state_version INTEGER, provider_receipt TEXT);
            CREATE TABLE cllm_metering_records (call_id TEXT PRIMARY KEY, external_reservation_ref TEXT, state TEXT,
                provider TEXT, tenant_ref TEXT, voice_dispatch_request TEXT, updated_at TEXT);
            CREATE TABLE ai_run_intents (id TEXT PRIMARY KEY, school_id TEXT, task_id TEXT, agent_code TEXT,
                reservation_id TEXT, account_ref TEXT, amount_minor INTEGER, state TEXT, settlement_action TEXT,
                settlement_outcome TEXT, settlement_basis TEXT, settlement_operation_id TEXT, pricing_decision TEXT,
                protocol_version TEXT, controllm_plan TEXT, prompt_hash TEXT, route TEXT, task_revision INTEGER,
                intent_version INTEGER, true_up TEXT, true_up_due_at TEXT, reason TEXT, reconcile_enabled INTEGER,
                reconcile_token TEXT, reconcile_error TEXT, reconcile_after TEXT, reconcile_attempts INTEGER DEFAULT 0, updated_at TEXT);
            CREATE TABLE ai_publications (publication_id TEXT PRIMARY KEY, tenant_scope TEXT, intent_id TEXT UNIQUE,
                task_id TEXT, task_revision INTEGER, intent_version INTEGER, delivery_id TEXT UNIQUE);
            CREATE TABLE cllm_cost_leaf_events (leaf_id TEXT PRIMARY KEY, tenant_scope TEXT, provider TEXT, provider_leaf_id TEXT,
                source_channel TEXT, run_id TEXT, attempt_id TEXT, kind TEXT, adjusts_leaf_id TEXT, pending_adjusts_provider_leaf_id TEXT,
                orphan_pending INTEGER, currency TEXT, cost_minor INTEGER);
        SQL);
        $base = ['school_id' => self::SCHOOL, 'agent_code' => 'tutor'];
        $task = $base + ['reservation_id' => 'hold', 'task_revision' => 1, 'pricing_decision' => 'paid'];
        DB::table('ai_tasks')->insert($task + ['id' => 'task', 'credits_cost' => '1.0000', 'status' => 'running']);
        DB::table('ai_run_executions')->insert($base + ['task_id' => 'task', 'id' => 'run', 'prompt' => 'question',
            'state' => AiRunExecution::READY, 'result' => json_encode(['text' => '{"message":"why?"}'])]);
        DB::table('ai_run_intents')->insert($task + ['id' => 'intent', 'task_id' => 'task', 'account_ref' => 'school:'.self::SCHOOL,
            'amount_minor' => 10000, 'intent_version' => 3, 'protocol_version' => 'v1', 'prompt_hash' => hash('sha256', 'question'),
            'route' => 'tutor:text', 'state' => 'captured', 'settlement_action' => 'capture', 'settlement_outcome' => 'confirmed',
            'settlement_operation_id' => 'run', 'settlement_basis' => 'metered']);
        $this->task = AiTask::query()->firstOrFail();
        $this->intent = AiRunIntent::query()->firstOrFail();
        $this->execution = AiRunExecution::query()->firstOrFail();
        $this->guard = new RunPaymentGuard;
        DB::table('cllm_metering_records')->insert(['call_id' => 'intent', 'external_reservation_ref' => 'hold', 'state' => 'unknown']);
        $app->instance(ReservationCoordinatorPort::class, new class
        {
            public function settleConservatively(string $id, string $reason): void
            {
                TestCase::assertSame(0, DB::transactionLevel());
                TestCase::assertSame('authorized', DB::table('ai_run_intents')->value('state'));
                TestCase::assertNull(DB::table('ai_run_intents')->value('settlement_basis'));
                TestCase::assertSame('timeout_conservative_capture', $reason);
                DB::table('cllm_metering_records')->where('call_id', $id)->update(['state' => 'settled_conservative']);
            }
        });
        $app->bind(MeteredQuotaDebitPort::class, static fn () => $app->make(EdufyTarifflerQuotaDebitAdapter::class));
        $app->bind(ReceiptAttestorPort::class, static fn () => $app->make(ProviderReceiptAttestor::class));
        $this->settle = new SettleRunExecution($this->createStub(CommerceReservations::class),
            $this->createStub(StateMachinePort::class), new AiTaskRunWriter);
    }

    protected function tearDown(): void
    {
        Facade::clearResolvedInstance('db');
        Facade::setFacadeApplication($this->facades);
        Container::setInstance($this->previous);
        if ($this->resolver === null) {
            Model::unsetConnectionResolver();
        } else {
            Model::setConnectionResolver($this->resolver);
        }
        parent::tearDown();
    }

    private function reserve(bool $metered): void
    {
        $this->intent->update(['state' => 'reserved', 'settlement_outcome' => null, 'settlement_action' => null,
            'settlement_basis' => null, 'settlement_operation_id' => null, 'protocol_version' => $metered ? 'v2' : 'v1',
            'reconcile_enabled' => true, 'reconcile_after' => now()->subHour(), 'controllm_plan' => $metered ? '{}' : null]);
    }

    private function timeout(): void
    {
        $this->reserve(true);
        $this->execution->update(['state' => AiRunExecution::UNCERTAIN, 'started_at' => now()->subHour()]);
        $this->settle->settleConservatively($this->intent, $this->execution);
        $this->intent->refresh();
    }

    public function test_timeout_opens_true_up_and_never_grants_publication(): void
    {
        $this->timeout();
        self::assertSame('provisional_timeout', $this->intent->settlement_outcome);
        self::assertSame('conservative_timeout', $this->intent->settlement_basis);
        self::assertNotNull($this->intent->true_up_due_at);
        self::assertSame('10000', json_decode($this->intent->true_up, true)['refund_minor']);
        $this->intent->settlement_outcome = 'confirmed';
        self::assertFalse(RunPaymentGuard::allows($this->task, $this->intent, $this->execution));
    }

    public function test_late_metered_result_loses_cas_without_a_second_debit(): void
    {
        $this->timeout();
        $this->execution->update(['state' => AiRunExecution::READY]);
        $this->settle->execute(self::SCHOOL, 'run');
        $this->intent->refresh();
        self::assertSame(4, $this->intent->intent_version);
        self::assertSame('provisional_timeout', $this->intent->settlement_outcome);
        self::assertSame('metered', json_decode($this->intent->true_up, true)['late_basis']);
        self::assertSame(0, DB::table('ai_publications')->count());
    }

    public function test_timeout_losing_to_normal_settlement_preserves_the_metered_winner(): void
    {
        $this->intent->update(['protocol_version' => 'v2', 'controllm_plan' => '{}']);
        $this->settle->settleConservatively($this->intent, $this->execution);
        self::assertSame('unknown', DB::table('cllm_metering_records')->value('state'));
        self::assertSame('metered', $this->intent->refresh()->settlement_basis);
        self::assertSame('confirmed', $this->intent->settlement_outcome);
        self::assertSame(3, $this->intent->intent_version);
        self::assertSame('conservative_timeout', json_decode($this->intent->true_up, true)['late_basis']);
    }

    public function test_true_up_returns_only_the_difference_and_absorbs_all_excess(): void
    {
        self::assertSame(['refund_minor' => '9999', 'absorbed_minor' => '0'], SettleRunExecution::trueUpAmounts(10000, '1'));
        self::assertSame(['refund_minor' => '0', 'absorbed_minor' => '7'], SettleRunExecution::trueUpAmounts(10000, '10007'));
        self::assertSame(['refund_minor' => '0', 'absorbed_minor' => '0'], SettleRunExecution::trueUpAmounts(10000, '10000'));
    }

    public function test_zero_unknown_price_is_blocked_and_only_explicit_free_passes(): void
    {
        $this->task->forceFill(['credits_cost' => '0', 'reservation_id' => null, 'pricing_decision' => null]);
        self::assertFalse($this->guard->captured($this->task));
        $this->task->pricing_decision = 'free';
        self::assertTrue($this->guard->captured($this->task));
        $this->guard->assertAdmittedForPublication($this->task, null);
    }

    public function test_publication_is_unique_and_bound_to_the_exact_task_revision_prompt_and_route(): void
    {
        self::assertTrue(RunPaymentGuard::allows($this->task, $this->intent, $this->execution));
        foreach (['task_id', 'task_revision', 'prompt_hash', 'route', 'state', 'settlement_action', 'settlement_outcome', 'settlement_basis'] as $field) {
            $changed = clone $this->intent;
            $changed->$field = $field === 'task_revision' ? 2 : 'changed';
            self::assertFalse(RunPaymentGuard::allows($this->task, $changed, $this->execution), $field);
        }
        $publish = fn () => $this->guard->publish($this->task, $this->execution, 'intent');
        DB::transaction($publish);
        self::assertSame(3, DB::table('ai_publications')->value('intent_version'));
        self::assertTrue($this->guard->captured($this->task));
        $this->expectException(UniqueConstraintViolationException::class);
        DB::transaction($publish);
    }

    public function test_publication_reloads_the_intent_in_the_output_transaction_and_rolls_back_with_it(): void
    {
        DB::beginTransaction();
        $this->guard->publish($this->task, $this->execution, 'intent');
        DB::rollBack();
        self::assertSame(0, DB::table('ai_publications')->count());
        DB::table('ai_run_intents')->update(['settlement_outcome' => 'unknown']);
        $this->expectException(LogicException::class);
        DB::transaction(fn () => $this->guard->publish($this->task, $this->execution, 'intent'));
    }

    public function test_socratic_gate_releases_the_hold_and_retains_unbilled_cost(): void
    {
        $this->reserve(false);
        $this->execution->update(['result' => ['text' => '{"message":"Шаг 1. Ответ: 42"}']]);
        $commerce = $this->createMock(CommerceReservations::class);
        $commerce->expects(self::never())->method('capture');
        $commerce->expects(self::once())->method('release')->with('run', 'hold')->willReturn(ReservationAnswer::settled('released', 'hold'));
        $machines = $this->createMock(StateMachinePort::class);
        $machines->expects(self::once())->method('fire')->with('task.cancel', 'ai_task', 'task', null)->willReturn('task');
        (new SettleRunExecution($commerce, $machines, new AiTaskRunWriter))->execute(self::SCHOOL, 'run');
        self::assertSame('released', $this->intent->refresh()->state);
        self::assertSame('unbilled_provider_cost', DB::table('cllm_cost_leaf_events')->value('source_channel'));
        self::assertSame(0, DB::table('ai_publications')->count());
    }

    public function test_capture_uses_run_id_and_commits_delivery_only_after_the_owner_confirmation(): void
    {
        $this->reserve(false);
        DB::table('ai_task_payloads')->insert(['ai_task_id' => 'task']);
        $this->execution->update(['result' => ['text' => '{"message":"why?"}', 'model' => 'text',
            'tokensIn' => 3, 'tokensOut' => 2, 'latencyMs' => 20]]);
        $commerce = $this->createMock(CommerceReservations::class);
        $commerce->expects(self::once())->method('capture')->with('run', 'hold', 10000)
            ->willReturnCallback(function (): ReservationAnswer {
                self::assertSame(0, DB::transactionLevel());
                self::assertNull(DB::table('ai_task_payloads')->value('output'));
                self::assertSame(0, DB::table('ai_publications')->count());

                return ReservationAnswer::settled('captured', 'hold');
            });
        $machines = $this->createMock(StateMachinePort::class);
        $machines->expects(self::once())->method('fire')->with('task.complete', 'ai_task', 'task', null)->willReturn('task');
        (new SettleRunExecution($commerce, $machines, new AiTaskRunWriter))->execute(self::SCHOOL, 'run');
        self::assertSame('metered', $this->intent->refresh()->settlement_basis);
        self::assertSame(AiRunExecution::PUBLISHED, $this->execution->refresh()->state);
        self::assertSame('{"message":"why?"}', DB::table('ai_task_payloads')->value('output'));
        self::assertTrue($this->guard->captured($this->task));
    }

    public function test_unknown_owner_reply_is_retried_with_the_original_run_key_and_cannot_publish(): void
    {
        $this->reserve(false);
        $commerce = $this->createMock(CommerceReservations::class);
        $commerce->expects(self::exactly(2))->method('capture')->with('run', 'hold', 10000)
            ->willReturn(ReservationAnswer::unknown('lost_reply'));
        $settlement = new SettleRunExecution($commerce, $this->createStub(StateMachinePort::class), new AiTaskRunWriter);
        $settlement->execute(self::SCHOOL, 'run');
        $settlement->execute(self::SCHOOL, 'run');
        $this->intent->refresh()->update(['reconcile_after' => now()->subMinute()]);
        $settlement->execute(self::SCHOOL, 'run');
        self::assertSame('unknown', $this->intent->refresh()->settlement_outcome);
        self::assertNull($this->intent->settlement_basis);
        self::assertSame(0, DB::table('ai_publications')->count());
    }

    public function test_paid_text_is_hidden_until_capture_and_streaming_is_disabled(): void
    {
        $this->reserve(false);
        self::assertFalse($this->guard->captured($this->task));
        $this->expectExceptionMessage('PAID_TEXT_STREAMING_DISABLED_V1');
        ReserveRunIntent::assertTextOnly('tutor', true);
    }

    public function test_coordinators_cannot_switch_the_admitted_protocol_in_either_direction(): void
    {
        foreach (['v1' => 'v2', 'v2' => 'v1'] as $version => $other) {
            $this->reserve($version === 'v2');
            ReserveRunIntent::assertProtocol($this->intent, $version);
            try {
                ReserveRunIntent::assertProtocol($this->intent, $other);
                self::fail('Mixed protocols admitted');
            } catch (LogicException $e) {
                self::assertSame('Run coordinator protocol mismatch.', $e->getMessage());
            }
        }
    }

    public function test_paid_voice_is_refused_at_admission(): void
    {
        foreach (['loqum.voice.live', 'voice', 'ai.run:loqum'] as $sku) {
            try {
                ReserveRunIntent::assertTextOnly($sku);
                self::fail('Voice admitted');
            } catch (LogicException $e) {
                self::assertSame('PAID_VOICE_DISABLED_V1', $e->getMessage());
            }
        }
    }

    public function test_guard_resolves_the_paid_flag_after_registration(): void
    {
        $app = new Application(dirname(__DIR__, 5).'/apps/ai');
        $app->instance('config', new Repository);
        (new AiCoreServiceProvider($app))->register();
        self::assertInstanceOf(UnmeteredPaymentGuard::class, $app->make(PaymentGuardPort::class));
        config(['aicore.paid_profile_enabled' => true]);
        self::assertInstanceOf(RunPaymentGuard::class, $app->make(PaymentGuardPort::class));
        config(['aicore.paid_profile_enabled' => false]);
        self::assertInstanceOf(UnmeteredPaymentGuard::class, $app->make(PaymentGuardPort::class));
    }

    public function test_timeout_cannot_capture_before_confirmation_and_retries_the_authorized_row(): void
    {
        $this->reserve(true);
        $this->execution->update(['state' => AiRunExecution::UNCERTAIN, 'started_at' => now()->subHour()]);
        $coordinator = app(ReservationCoordinatorPort::class);
        app()->instance(ReservationCoordinatorPort::class, new class
        {
            public function settleConservatively(string $id, string $reason): void
            {
                throw new LogicException('Owner rejected timeout');
            }
        });
        try {
            $this->settle->settleConservatively($this->intent, $this->execution);
            self::fail('Owner rejection was ignored');
        } catch (LogicException $error) {
            self::assertSame('Owner rejected timeout', $error->getMessage());
        }
        self::assertSame('authorized', $this->intent->refresh()->state);
        self::assertNull($this->intent->settlement_basis);
        self::assertNull($this->intent->true_up_due_at);
        app()->instance(ReservationCoordinatorPort::class, $coordinator);
        $this->settle->settleConservatively($this->intent, $this->execution);
        self::assertSame('provisional_timeout', $this->intent->refresh()->settlement_outcome);
        self::assertSame(4, $this->intent->intent_version);
    }

    public function test_recovery_replays_the_timeout_cas_after_an_owner_commit_and_late_answer(): void
    {
        $this->reserve(true);
        $this->execution->update(['started_at' => now()->subHour()]);
        $this->intent->update(['state' => 'authorized', 'settlement_action' => 'capture', 'settlement_operation_id' => 'run',
            'settlement_outcome' => 'pending']);
        DB::table('cllm_metering_records')->update(['state' => 'settled_conservative']);
        $this->reconcile($this->createStub(CommerceReservations::class));
        self::assertSame('provisional_timeout', $this->intent->refresh()->settlement_outcome);
        self::assertSame(4, $this->intent->intent_version);
        self::assertSame(0, DB::table('ai_publications')->count());
    }

    public function test_timeout_contending_with_a_metered_reply_preserves_the_cas_winner(): void
    {
        $this->reserve(true);
        $this->execution->update(['started_at' => now()->subHour()]);
        $this->intent->update(['state' => 'authorized', 'settlement_action' => 'capture', 'settlement_operation_id' => 'run',
            'settlement_outcome' => 'pending']);
        app()->instance(ReservationCoordinatorPort::class, new class($this->settle)
        {
            public function __construct(private SettleRunExecution $settle) {}

            public function settleConservatively(string $id, string $reason): void
            {
                DB::transaction(fn () => $this->settle->confirmMetered(AiRunIntent::query()->findOrFail($id),
                    ReservationAnswer::settled('captured', 'hold')));
                DB::table('cllm_metering_records')->update(['state' => 'settled']);
            }
        });
        $this->settle->settleConservatively($this->intent, $this->execution);
        self::assertSame('metered', $this->intent->refresh()->settlement_basis);
        self::assertSame(4, $this->intent->intent_version);
        self::assertSame('conservative_timeout', json_decode($this->intent->true_up, true)['late_basis']);
        self::assertSame(0, DB::table('ai_publications')->count());
    }

    private function reconcile(CommerceReservations $commerce): array
    {
        DB::table('ai_run_intents')->update(['updated_at' => now()->subHour(), 'reconcile_after' => now()->subHour()]);
        $settle = new SettleRunExecution($commerce, $this->createStub(StateMachinePort::class), new AiTaskRunWriter);

        return (new ReconcileRunPayments($commerce, $settle))->execute(self::SCHOOL);
    }

    public function test_recovery_uses_the_run_as_key_for_a_newly_ready_capture(): void
    {
        $this->reserve(false);
        $commerce = $this->createMock(CommerceReservations::class);
        $commerce->expects(self::once())->method('status')->willReturn(ReservationAnswer::reserved('hold', 'later'));
        $commerce->expects(self::once())->method('capture')->with('run', 'hold', 10000)->willReturn(ReservationAnswer::unknown('lost_reply'));
        self::assertSame(1, $this->reconcile($commerce)['retried']);
        self::assertSame('authorized', $this->intent->refresh()->state);
        self::assertSame('run', $this->intent->settlement_operation_id);
        self::assertSame('unknown', $this->intent->settlement_outcome);
        self::assertSame(0, DB::table('ai_publications')->count());
    }

    public function test_expired_missing_fact_refund_replays_until_owner_confirmation_and_stays_private(): void
    {
        $this->timeout();
        $this->execution->update(['provider_reservation_id' => 'hold', 'provider_attempt' => 'exec:call:1', 'dispatch_fence' => 7]);
        $this->intent->update(['true_up' => json_encode(['reason' => 'missing_leaf_facts',
            'refund_minor' => '10000', 'refund_key' => 'timeout-refund:run'])]);
        $wire = new class
        {
            public array $requests = [];

            public function statusV2(string $key, array $payload): WireResult
            {
                return WireResult::success($key, 200, 'done', null, ['result' => [
                    'reservation_id' => 'hold', 'attempt' => 'exec:call:1', 'fence' => 7, 'state' => 'settled_conservative',
                    'effects' => ['refund_effect' => ['status' => 'not_started']], 'fact_id' => 'fact', 'usage_revision' => 1,
                    'usage_revision_digest' => str_repeat('f', 64),
                ]], false);
            }

            public function refundV2(string $key, array $payload): WireResult
            {
                $this->requests[] = [$key, $payload, DB::transactionLevel()];
                if (count($this->requests) === 1) {
                    throw new LogicException('Lost refund reply');
                }

                return WireResult::success($key, 200, 'done', null, ['result' => [
                    'state' => 'settled', 'reservation_id' => 'hold', 'effect_key' => $key,
                    'refunded_credits_minor' => '10000', 'settled_credits_minor' => '0',
                ]], true);
            }
        };
        app()->instance(EdufyTarifflerQuotaDebitAdapter::class, $wire);
        app()->instance(ProviderReceiptAttestor::class, new class
        {
            public function attest(string $key, string $deadline, string $attempt, string $reservation, int $fence, array $usage): array
            {
                return ['provider_receipt_ref' => $key, 'provider_attempt_id' => $attempt];
            }
        });
        $commerce = $this->createStub(CommerceReservations::class);
        $this->reconcile($commerce);
        self::assertSame([], $wire->requests);
        $this->intent->update(['true_up_due_at' => now()->subMinute()]);
        $this->reconcile($commerce);
        self::assertNotNull($this->intent->refresh()->true_up_due_at);
        $this->reconcile($commerce);
        $this->reconcile($commerce);
        self::assertCount(2, $wire->requests);
        self::assertSame($wire->requests[0], $wire->requests[1]);
        [$key, $payload, $depth] = $wire->requests[0];
        self::assertSame(0, $depth);
        self::assertSame('timeout-refund:run', $key);
        self::assertSame('10000', $payload['refund_credits_minor']);
        self::assertSame('0', $payload['final_actual_credits_minor']);
        self::assertSame(0, array_sum($payload['confirmed_breakdown']));
        self::assertNull($this->intent->refresh()->true_up_due_at);
        self::assertSame('provisional_timeout', $this->intent->settlement_outcome);
        self::assertSame(0, DB::table('ai_publications')->count());
    }

    public function test_recovery_confirms_lost_authorized_capture_by_status_and_publishes_once(): void
    {
        $this->reserve(false);
        $this->execution->update(['result' => ['text' => '{"message":"why?"}', 'model' => 'text',
            'tokensIn' => 3, 'tokensOut' => 2, 'latencyMs' => 20]]);
        DB::table('ai_task_payloads')->insert(['ai_task_id' => 'task']);
        $commerce = $this->createMock(CommerceReservations::class);
        $commerce->expects(self::once())->method('capture')->with('run', 'hold', 10000)->willReturn(ReservationAnswer::unknown('lost_reply'));
        $commerce->expects(self::once())->method('status')->with('hold')->willReturn(ReservationAnswer::settled('captured', 'hold'));
        (new SettleRunExecution($commerce, $this->createStub(StateMachinePort::class), new AiTaskRunWriter))->execute(self::SCHOOL, 'run');
        self::assertSame('authorized', $this->intent->refresh()->state);
        self::assertSame(1, $this->reconcile($commerce)['confirmed']);
        self::assertSame('metered', $this->intent->refresh()->settlement_basis);
        self::assertSame(4, $this->intent->intent_version);
        self::assertNull($this->intent->reconcile_token);
        self::assertSame(1, DB::table('ai_publications')->count());
        self::assertSame(0, $this->reconcile($commerce)['checked']);
    }

    public function test_recovery_applies_policy_before_selecting_a_financial_command(): void
    {
        $this->reserve(false);
        $this->execution->update(['result' => ['text' => '{"message":"Шаг 1. Ответ: 42"}']]);
        $commerce = $this->createMock(CommerceReservations::class);
        $commerce->expects(self::once())->method('status')->willReturn(ReservationAnswer::reserved('hold', 'later'));
        $commerce->expects(self::never())->method('capture');
        $commerce->expects(self::once())->method('release')->with('run', 'hold')->willReturn(ReservationAnswer::settled('released', 'hold'));
        self::assertSame(1, $this->reconcile($commerce)['confirmed']);
        self::assertSame('released', $this->intent->refresh()->state);
        self::assertSame('unbilled_provider_cost', DB::table('cllm_cost_leaf_events')->value('source_channel'));
        self::assertSame(0, DB::table('ai_publications')->count());
    }

    public function test_linked_cancelled_run_is_recoverable_before_dispatch(): void
    {
        $this->reserve(false);
        $this->intent->update(['reconcile_enabled' => false]);
        $this->execution->update(['state' => AiRunExecution::QUEUED]);
        $this->task->update(['status' => 'cancelled']);
        ReserveRunIntent::bindExecution($this->execution);
        $commerce = $this->createMock(CommerceReservations::class);
        $commerce->expects(self::once())->method('status')->willReturn(ReservationAnswer::reserved('hold', 'later'));
        $commerce->expects(self::once())->method('release')->with('run', 'hold')->willReturn(ReservationAnswer::settled('released', 'hold'));
        self::assertSame(1, $this->reconcile($commerce)['confirmed']);
        self::assertSame(AiRunExecution::RELEASED, $this->execution->refresh()->state);
    }

    public function test_metered_socratic_release_is_signed_for_the_dispatched_attempt(): void
    {
        $this->reserve(true);
        $this->execution->update(['attempt_dispatched' => true, 'provider_reservation_id' => 'hold',
            'provider_attempt' => 'exec:call:1', 'physical_call_id' => 'call', 'dispatch_fence' => 7, 'dispatch_state_version' => 2,
            'result' => ['text' => '{"message":"Шаг 1. Ответ: 42"}']]);
        $keys = sodium_crypto_sign_keypair();
        config(['aicore.receipt_signing_secret' => base64_encode(sodium_crypto_sign_secretkey($keys))]);
        $wire = new class
        {
            public array $requests = [];

            public function releaseV2(string $key, array $payload): WireResult
            {
                $this->requests[] = [$key, $payload];

                return WireResult::success($key, 200, 'done', null, ['result' => [
                    'state' => 'released', 'reservation_id' => 'hold', 'state_version' => 3,
                ]], false);
            }
        };
        app()->instance(EdufyTarifflerQuotaDebitAdapter::class, $wire);
        $this->settle->execute(self::SCHOOL, 'run');
        self::assertCount(1, $wire->requests);
        [$key, $payload] = $wire->requests[0];
        self::assertSame('run', $key);
        $prefix = 'edufy:policy_rejected:v1:';
        self::assertStringStartsWith($prefix, $payload['no_effect_ref']);
        self::assertTrue(sodium_crypto_sign_verify_detached(base64_decode(substr($payload['no_effect_ref'], strlen($prefix))),
            json_encode([$prefix, 'hold', 'exec:call:1', 7, 2]), sodium_crypto_sign_publickey($keys)));
        self::assertSame('released', $this->intent->refresh()->state);
        self::assertSame('unbilled_provider_cost', DB::table('cllm_cost_leaf_events')->value('source_channel'));
        self::assertSame(0, DB::table('ai_publications')->count());
    }
}
