<?php

declare(strict_types=1);

namespace AiCore\Tests\Feature\Run;

use AiCore\Application\Cost\LeafCostLedgerService;
use AiCore\Application\Ports\Commerce\CommerceReservations;
use AiCore\Application\Ports\Commerce\CreditUnits;
use AiCore\Application\Ports\Commerce\ReservationAnswer;
use AiCore\Application\Run\AiTaskRunWriter;
use AiCore\Application\Run\RunPaymentGuard;
use AiCore\Application\Run\SettleRunExecution;
use AiCore\Domain\Enums\AiTaskStatus;
use AiCore\Domain\Models\AiRunExecution;
use AiCore\Domain\Models\AiRunIntent;
use AiCore\Domain\Models\AiTask;
use AiCore\Tests\Support\CommittedRunDatabase;
use Edufy\Kernel\StateMachine\StateMachinePort;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Testing\ServiceTestCase;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;

final class Phase03ExitPaidContourSmokeTest extends ServiceTestCase
{
    use CommittedRunDatabase;

    public function test_s08_uncertain_hold_and_s09_replayed_metered_confirmation(): void
    {
        self::assertSame('pgsql', DB::connection()->getDriverName());
        $school = (string) Str::uuid7();
        app(TenantContext::class)->runFor(new TenantKey('school', $school), function () use ($school): void {
            $owner = $this->createMock(CommerceReservations::class);
            $owner->expects(self::never())->method('release');
            $owner->expects(self::never())->method('capture');
            $settle = new SettleRunExecution($owner, $this->createStub(StateMachinePort::class), new AiTaskRunWriter);
            $guard = new RunPaymentGuard;

            // S08. Expiry is not proof of no provider effect. The original 8 XCR stay held.
            [$task, $intent, $run] = $this->paidRun($school, 'v1');
            try {
                $settle->execute($school, $run->getKey(), 'release');
                self::fail('Uncertain call released');
            } catch (LogicException $exception) {
                self::assertSame('Cannot release while the provider outcome is uncertain.', $exception->getMessage());
            }
            $intent = $this->reloadIntent($school, $intent->id);
            self::assertSame('reserved', $intent->state);
            self::assertSame(2 * CreditUnits::SCALE, 10 * CreditUnits::SCALE - $intent->amount_minor);
            self::assertFalse($guard->captured($task));
            self::assertFalse(DB::table('ai_publications')->where('intent_id', $intent->id)->exists());

            // S09. The owner returns the same confirmation twice after a lost capture reply.
            [$task, $intent, $run] = $this->paidRun($school, 'v2');
            self::assertFalse($guard->captured($task));
            self::assertNotNull($intent->reservation_id);
            $answer = ReservationAnswer::settled('captured', $intent->reservation_id);
            $intent = DB::transaction(function () use ($school, $settle, $answer, $intent, $guard, $run, $task): AiRunIntent {
                self::assertTrue($settle->confirmMetered($intent, $answer));
                self::assertFalse($settle->confirmMetered($this->reloadIntent($school, $intent->id), $answer));
                $intent = $this->reloadIntent($school, $intent->id);
                self::assertSame(2, $intent->getAttribute('intent_version'));
                self::assertSame($run->getKey(), $intent->settlement_operation_id);
                self::assertSame('metered', $intent->getAttribute('settlement_basis'));
                self::assertFalse($guard->captured($task));
                $conservative = clone $intent;
                $conservative->setAttribute('settlement_basis', 'conservative_timeout');
                self::assertFalse(RunPaymentGuard::allows($task, $conservative, $run));
                $guard->publish($task, $run, $intent->id);

                return $intent;
            });
            self::assertTrue($guard->captured($task));
            $guard->assertAdmittedForPublication($task, $intent);
            $publication = (array) DB::table('ai_publications')->where('intent_id', $intent->id)->sole();
            foreach (['intent_id', 'delivery_id'] as $unique) {
                $duplicate = [$unique => $publication[$unique]] + ['publication_id' => (string) Str::uuid7(),
                    'intent_id' => (string) Str::uuid7(), 'delivery_id' => (string) Str::uuid7()] + $publication;
                try {
                    DB::transaction(fn () => DB::table('ai_publications')->insert($duplicate));
                    self::fail("Missing UNIQUE on {$unique}");
                } catch (UniqueConstraintViolationException $exception) {
                    self::assertSame('23505', $exception->errorInfo[0] ?? null);
                }
            }
            self::assertSame(1, DB::table('ai_publications')->where('intent_id', $intent->id)->count());
            $this->checkCosts('school:'.$school, $run->getKey());
        });
    }

    /** @return array{AiTask, AiRunIntent, AiRunExecution} */
    private function paidRun(string $school, string $protocol): array
    {
        $lost = $protocol === 'v2';
        $base = ['school_id' => $school, 'agent_code' => 'lesson_summary'];
        DB::table('ai_agents')->insertOrIgnore(['id' => (string) Str::uuid7(), 'code' => $base['agent_code'],
            'name' => 'Phase 03', 'autonomy' => 'confirm', 'credit_price' => '8.0000']);
        $paid = $base + ['reservation_id' => (string) Str::uuid7(), 'pricing_decision' => 'paid'];
        $task = AiTask::factory()->createOne($paid + [
            'agent_id' => DB::table('ai_agents')->where('code', $base['agent_code'])->soleValue('id'),
            'status' => AiTaskStatus::Running->value,
            'credits_cost' => '8.0000',
        ])->refresh();
        $taskId = $task->id;
        $run = AiRunExecution::query()->create($base + ['task_id' => $taskId, 'prompt' => 'question',
            'state' => $lost ? AiRunExecution::READY : AiRunExecution::UNCERTAIN, 'attempt_dispatched' => true,
            'result' => $lost ? ['text' => 'answer'] : null]);
        $intent = AiRunIntent::query()->create($paid + ['operation_id' => (string) Str::uuid7(), 'task_id' => $taskId,
            'account_ref' => 'school:'.$school, 'amount_minor' => 8 * CreditUnits::SCALE, 'lease_expires_at' => now()->subMinute(),
            'protocol_version' => $protocol, 'controllm_plan' => $lost ? '{}' : null, 'prompt_hash' => hash('sha256', 'question'),
            'route' => RunPaymentGuard::route($base['agent_code']), 'state' => $lost ? 'authorized' : 'reserved',
            'settlement_action' => $lost ? 'capture' : null, 'settlement_operation_id' => $lost ? $run->getKey() : null,
            'settlement_outcome' => $lost ? 'unknown' : null]);

        return [$task, $this->reloadIntent($school, $intent->id), $run];
    }

    private function reloadIntent(string $school, string $intentId): AiRunIntent
    {
        return AiRunIntent::query()->where('ai_run_intents.school_id', $school)->findOrFail($intentId);
    }

    private function checkCosts(string $scope, string $run): void
    {
        $ledger = new LeafCostLedgerService(DB::connection());
        $ledger->record($scope, $run, 'a1', 'USD', ['provider' => 'openai', 'provider_leaf_id' => 'txt_1',
            'source_channel' => 'http_response', 'kind' => 'known', 'cost_minor' => 7]);
        $voice = ['provider' => 'loqum', 'source_channel' => 'loqum_relay'];
        $ledger->record($scope, $run, 'a2', 'USD', $voice + ['provider_leaf_id' => 'voc_1_unk',
            'kind' => 'unknown_placeholder', 'cost_minor' => null]);
        self::assertFalse($ledger->aggregate($scope, $run)['complete']);
        $event = $voice + ['provider_leaf_id' => 'voc_1', 'kind' => 'known', 'cost_minor' => 3];
        $first = $ledger->record($scope, $run, 'a2', 'USD', $event + ['supersedes' => 'voc_1_unk']);
        $replay = $ledger->record($scope, $run, 'a2', 'USD', ['source_channel' => 'provider_webhook'] + $event);
        self::assertSame(['leaf_id' => $first['leaf_id'], 'duplicate' => true], $replay);
        $ledger->record($scope, $run, 'a2', 'USD', $voice + ['provider_leaf_id' => 'voc_1_adj',
            'kind' => 'adjustment_delta', 'adjusts' => 'voc_1', 'cost_minor' => -1]);
        self::assertSame(['complete' => true, 'total_minor' => 9, 'has_unknown' => false, 'orphan_pending' => false],
            $ledger->aggregate($scope, $run));
    }
}
