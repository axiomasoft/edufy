<?php

declare(strict_types=1);

namespace AiCore\Tests\Unit;

use AiCore\Application\Cost\LeafCostLedgerService;
use AiCore\Application\Ports\Commerce\CommerceReservations;
use AiCore\Application\Ports\Commerce\ReservationAnswer;
use AiCore\Application\Run\AiTaskRunWriter;
use AiCore\Application\Run\ReserveRunIntent;
use AiCore\Application\Run\RunPaymentGuard;
use AiCore\Application\Run\SettleRunExecution;
use AiCore\Domain\Models\AiRunExecution;
use AiCore\Domain\Models\AiRunIntent;
use AiCore\Domain\Models\AiTask;
use DomainException;
use Edufy\Kernel\StateMachine\StateMachinePort;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\UniqueConstraintViolationException;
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
        $app = new class extends Container {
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
                prompt TEXT, state TEXT, result TEXT, started_at TEXT, updated_at TEXT);
            CREATE TABLE ai_run_intents (id TEXT PRIMARY KEY, school_id TEXT, task_id TEXT, agent_code TEXT,
                reservation_id TEXT, account_ref TEXT, amount_minor INTEGER, state TEXT, settlement_action TEXT,
                settlement_outcome TEXT, settlement_basis TEXT, settlement_operation_id TEXT, pricing_decision TEXT,
                protocol_version TEXT, controllm_plan TEXT, prompt_hash TEXT, route TEXT, task_revision INTEGER,
                intent_version INTEGER, true_up TEXT, true_up_due_at TEXT, reason TEXT, reconcile_enabled INTEGER,
                reconcile_error TEXT, reconcile_after TEXT, reconcile_attempts INTEGER DEFAULT 0, updated_at TEXT);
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
            'controllm_plan' => $metered ? '{}' : null]);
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
        try {
            $this->settle->settleConservatively($this->intent, $this->execution);
            self::fail('Timeout charged an already captured run.');
        } catch (LogicException $exception) {
            self::assertSame('Conservative capture lost the settlement race.', $exception->getMessage());
        }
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

    public function test_paid_voice_is_refused_at_admission_and_on_the_owner_rate_card(): void
    {
        require_once dirname(__DIR__, 4).'/commerce/Billing/src/Application/Reservations/AuthorizeDispatchHandler.php';
        foreach (['loqum.voice.live', 'voice', 'ai.run:loqum'] as $sku) {
            try {
                ReserveRunIntent::assertTextOnly($sku);
                self::fail('Voice admitted');
            } catch (LogicException $e) {
                self::assertSame('PAID_VOICE_DISABLED_V1', $e->getMessage());
            }
            try {
                \Billing\Application\Reservations\AuthorizeDispatchHandler::assertAllowed($sku, '{"entry":{"provider":"text","model":"small"}}');
                self::fail('Voice authorized');
            } catch (DomainException $e) {
                self::assertSame('PAID_VOICE_DISABLED_V1', $e->getMessage());
            }
        }
        $this->expectExceptionMessage('PAID_VOICE_DISABLED_V1');
        \Billing\Application\Reservations\AuthorizeDispatchHandler::assertAllowed('ai.credits', '{"entry":{"provider":"loqum","model":"live"}}');
    }
}
