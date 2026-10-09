<?php

declare(strict_types=1);

use AiCore\Application\Reconciliation\ReconcileCreditBijection;
use AiCore\Database\Seeders\AiAgentsSeeder;
use AiCore\Domain\Enums\AiTaskStatus;
use AiCore\Domain\Models\AiAgent;
use AiCore\Domain\Models\AiTask;
use AiCore\Application\Ports\Commerce\CreditEntryType;
use AiCore\Application\Ports\Commerce\CreditLedger;
use AiCore\Application\Ports\Commerce\CreditLedgerQuery;
use Billing\Domain\Models\CreditAccount;
use Billing\Domain\Models\CreditEntry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Edufy\Kernel\Tenancy\TenantContext;
use Platform\Domain\Models\AuditLog;
use Platform\Domain\Models\DomainEventOutbox;
use SchoolOrg\Domain\Models\School;

require_once dirname(__DIR__, 6).'/modules/commerce/Billing/tests/Feature/Ledger/support.php';

uses(RefreshDatabase::class)->group('AiCoreReconciliation');

beforeEach(function (): void {
    seedBillingLedger();
    test()->seed(AiAgentsSeeder::class);
    Cache::flush();
});

afterEach(function (): void {
    app(TenantContext::class)->clear();
});

describe('AiCoreReconciliation credit bijection', function (): void {
    it('backfills a completed task without a canonical consume exactly once', function (): void {
        $school = School::factory()->create();
        $account = app(TenantContext::class)->runPlatform(
            fn (): CreditAccount => CreditAccount::factory()->create([
                'holder_type' => $school->getMorphClass(),
                'holder_id' => $school->id,
                'balance' => '100.0000',
            ]),
        );
        $taskId = (string) Str::uuid7();
        $taskMorph = (new AiTask)->getMorphClass();

        app(TenantContext::class)->runPlatform(function () use ($account): void {
            app(CreditLedger::class)->grant(accountId: $account->id, amount: '100.0000', periodKey: now()->format('Y-m'));
        });

        app(TenantContext::class)->runForSchool(
            schoolId: $school->id,
            operation: function () use ($account, $taskId, $school): void {
                $agent = AiAgent::query()->where('code', 'homework_check')->firstOrFail();
                AiTask::factory()->create([
                    'id' => $taskId,
                    'agent_id' => $agent->id,
                    'agent_code' => $agent->code,
                    'school_id' => $school->id,
                    'status' => AiTaskStatus::Completed->value,
                    'credits_cost' => '3.5000',
                    'credit_account_id' => $account->id,
                    'finished_at' => now()->subMinutes(10),
                ]);
            },
        );

        app(TenantContext::class)->runPlatform(function () use ($taskId, $taskMorph, $school): void {
            $first = app(ReconcileCreditBijection::class)->execute();
            $entryId = app(TenantContext::class)->runForSchool(
                schoolId: $school->id,
                operation: fn (): ?string => app(CreditLedgerQuery::class)->consumeEntryId(referenceType: $taskMorph, referenceId: $taskId),
            );

            expect($first['tasks_backfilled'])->toBe(1)
                ->and($entryId)->not->toBeNull()
                ->and(CreditEntry::query()->where('reference_type', $taskMorph)->where('reference_id', $taskId)->count())->toBe(1);

            $second = app(ReconcileCreditBijection::class)->execute();
            expect($second['tasks_backfilled'])->toBe(0)
                ->and(CreditEntry::query()->where('reference_type', $taskMorph)->where('reference_id', $taskId)->count())->toBe(1);
        });
    });

    it('compensates consume orphans with a non-empty adjustment comment', function (): void {
        $account = ledgerAccount(balance: '100.0000');
        $orphanTaskId = (string) Str::uuid7();
        $taskMorph = (new AiTask)->getMorphClass();

        app(TenantContext::class)->runPlatform(function () use ($account, $orphanTaskId, $taskMorph): void {
            app(CreditLedger::class)->grant(accountId: $account->id, amount: '100.0000', periodKey: now()->format('Y-m'));
            app(CreditLedger::class)->consume(
                accountId: $account->id,
                amount: '2.0000',
                referenceType: $taskMorph,
                referenceId: $orphanTaskId,
            );

            $result = app(ReconcileCreditBijection::class)->execute();

            expect($result['orphan_adjustments'])->toBe(1)
                ->and(
                    CreditEntry::query()
                        ->where('account_id', $account->id)
                        ->where('entry_type', CreditEntryType::Adjustment->value)
                        ->whereNotNull('comment')
                        ->count(),
                )->toBe(1)
                ->and(DomainEventOutbox::query()->where('name', 'aicore.credit.bijection_repair')->count())->toBe(1)
                ->and(AuditLog::query()->where('action', 'aicore.reconcile.credit_repair')->count())->toBe(1);
        });
    });

    it('runs through the ai:reconcile:credits console command', function (): void {
        app(TenantContext::class)->runPlatform(function (): void {
            expect(Artisan::call('ai:reconcile:credits'))->toBe(0);
        });
    });
});
