<?php

declare(strict_types=1);

use AiCore\Application\Ports\Commerce\CreditLedger;
use AiCore\Application\Reconciliation\CreditSpendReport;
use AiCore\Database\Seeders\AiAgentsSeeder;
use AiCore\Domain\Enums\AiTaskStatus;
use AiCore\Domain\Models\AiAgent;
use AiCore\Domain\Models\AiTask;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;

require_once dirname(__DIR__, 6).'/modules/commerce/Billing/tests/Feature/Ledger/support.php';

uses(RefreshDatabase::class)->group('AiCoreReconciliation');

beforeEach(function (): void {
    seedBillingLedger();
    test()->seed(AiAgentsSeeder::class);
});

afterEach(function (): void {
    app(TenantContext::class)->clear();
});

describe('AiCoreReconciliation credit spend report', function (): void {
    it('aggregates spend by agent and matches total consume', function (): void {
        $account = ledgerAccount(balance: '0.0000');
        $taskMorph = (new AiTask)->getMorphClass();

        app(TenantContext::class)->runFor(TenantKey::platform(), function () use ($account, $taskMorph): void {
            $ledger = app(CreditLedger::class);
            $ledger->grant(accountId: $account->id, amount: '50.0000', periodKey: now()->format('Y-m'));

            $taskA = (string) Str::uuid7();
            $taskB = (string) Str::uuid7();

            $homeworkAgent = AiAgent::query()->where('code', 'homework_check')->firstOrFail();
            $recommendationsAgent = AiAgent::query()->where('code', 'recommendations')->firstOrFail();

            AiTask::factory()->create([
                'id' => $taskA,
                'agent_id' => $homeworkAgent->id,
                'agent_code' => $homeworkAgent->code,
                'student_id' => null,
                'initiated_by' => null,
                'status' => AiTaskStatus::Completed->value,
                'credits_cost' => '2.0000',
                'credit_account_id' => $account->id,
                'finished_at' => now(),
            ]);
            AiTask::factory()->create([
                'id' => $taskB,
                'agent_id' => $recommendationsAgent->id,
                'agent_code' => $recommendationsAgent->code,
                'student_id' => null,
                'initiated_by' => null,
                'status' => AiTaskStatus::Completed->value,
                'credits_cost' => '3.0000',
                'credit_account_id' => $account->id,
                'finished_at' => now(),
            ]);

            $ledger->consume(accountId: $account->id, amount: '2.0000', referenceType: $taskMorph, referenceId: $taskA);
            $ledger->consume(accountId: $account->id, amount: '3.0000', referenceType: $taskMorph, referenceId: $taskB);

            $report = app(CreditSpendReport::class)->execute(
                accountId: $account->id,
                from: now()->startOfMonth()->toDateTimeImmutable(),
                to: now()->toDateTimeImmutable(),
            );

            expect($report['total_consume'])->toBe('5.0000')
                ->and(collect($report['rows'])->sum(fn (array $row): float => (float) $row['credits']))->toBe(5.0)
                ->and(collect($report['rows'])->pluck('agent_code')->all())->toContain('homework_check', 'recommendations');
        });
    });
});
