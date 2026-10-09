<?php

declare(strict_types=1);

use AiCore\Database\Seeders\AiAgentsSeeder;
use AiCore\Domain\Enums\AgentCode;
use AiCore\Domain\Enums\AiTaskStatus;
use AiCore\Domain\Models\AiTask;
use Billing\Contracts\CreditLedger;
use Billing\Domain\Models\CreditEntry;
use Billing\Infrastructure\Detectors\OrphanConsumeEntryDetector;
use Billing\Infrastructure\Detectors\TerminalFailureWithConsumeDetector;
use Edufy\Kernel\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use SchoolOrg\Domain\Models\School;

require_once __DIR__.'/support.php';
require_once dirname(__DIR__, 6).'/modules/ai/AiCore/tests/Feature/Lifecycle/support.php';

uses(RefreshDatabase::class)->group('BillingInvariants');

beforeEach(function (): void {
    seedBillingLedger();
    test()->seed(AiAgentsSeeder::class);
});

afterEach(function (): void {
    app(TenantContext::class)->clear();
});

describe('BillingInvariants inv 41', function (): void {
    it('detector returns zero on a clean database slice', function (): void {
        expect(billingRunDetector(fn () => app(OrphanConsumeEntryDetector::class)->entryIds()))->toBe([])
            ->and(billingRunDetector(fn () => app(TerminalFailureWithConsumeDetector::class)->taskIds()))->toBe([]);
    });

    it('detector returns orphan consume rows and terminal failures that still carry consume', function (): void {
        $account = ledgerAccount(balance: '50.0000');
        $school = School::factory()->create();
        $orphanTaskId = (string) Str::uuid7();
        $failedTaskId = (string) Str::uuid7();
        $taskMorph = (new AiTask)->getMorphClass();

        billingRunDetector(function () use ($account, $orphanTaskId, $taskMorph): void {
            app(CreditLedger::class)->grant(accountId: $account->id, amount: '50.0000', periodKey: '2026-09');
            app(CreditLedger::class)->consume(
                accountId: $account->id,
                amount: '2.0000',
                referenceType: $taskMorph,
                referenceId: $orphanTaskId,
            );
        });

        $orphanEntryId = billingRunDetector(
            fn (): string => (string) CreditEntry::query()->where('reference_id', $orphanTaskId)->value('id'),
        );

        app(TenantContext::class)->runForSchool(
            schoolId: $school->id,
            operation: function () use ($school, $account, $failedTaskId): void {
                $agent = aiAgent(code: AgentCode::HomeworkCheck->value);
                AiTask::factory()->create([
                    'id' => $failedTaskId,
                    'agent_id' => $agent->id,
                    'agent_code' => $agent->code,
                    'school_id' => $school->id,
                    'status' => AiTaskStatus::Failed->value,
                    'credits_cost' => '3.0000',
                    'credit_account_id' => $account->id,
                    'finished_at' => now(),
                ]);
            },
        );

        billingRunDetector(function () use ($account, $failedTaskId, $taskMorph): void {
            app(CreditLedger::class)->consume(
                accountId: $account->id,
                amount: '3.0000',
                referenceType: $taskMorph,
                referenceId: $failedTaskId,
            );
        });

        expect(billingRunDetector(fn () => app(OrphanConsumeEntryDetector::class)->entryIds()))->toBe([$orphanEntryId])
            ->and(billingRunDetector(fn () => app(TerminalFailureWithConsumeDetector::class)->taskIds()))->toBe([$failedTaskId]);
    });

    it('rolls back a consume when the surrounding transaction fails after append', function (): void {
        $account = ledgerAccount(balance: '0.0000');
        ledgerGrant(account: $account, amount: '20.0000');

        billingRunDetector(function () use ($account): void {
            try {
                DB::transaction(function () use ($account): void {
                    app(CreditLedger::class)->consume(
                        accountId: $account->id,
                        amount: '3.0000',
                        referenceType: 'probe',
                        referenceId: (string) Str::uuid7(),
                    );
                    throw new RuntimeException('post-consume failure');
                });
                test()->fail('Expected transaction failure');
            } catch (RuntimeException $exception) {
                expect($exception->getMessage())->toBe('post-consume failure');
            }

            expect(CreditEntry::query()->where('account_id', $account->id)->where('entry_type', 'consume')->count())->toBe(0);
        });
    });
});
