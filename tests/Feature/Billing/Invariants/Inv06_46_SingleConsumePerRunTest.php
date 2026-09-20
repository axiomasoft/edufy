<?php

declare(strict_types=1);

use AiCore\Database\Seeders\AiAgentsSeeder;
use AiCore\Domain\Enums\AiTaskStatus;
use AiCore\Domain\Models\AiTask;
use Billing\Contracts\CreditLedger;
use Billing\Infrastructure\Detectors\ConsumeWithoutReferenceDetector;
use Billing\Infrastructure\Detectors\UnconsumedCompletedTaskDetector;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Platform\Contracts\TenantContext;
use SchoolOrg\Domain\Models\School;

require_once __DIR__.'/support.php';
require_once __DIR__.'/../../AiCore/Lifecycle/support.php';

uses(RefreshDatabase::class)->group('BillingInvariants');

beforeEach(function (): void {
    seedBillingLedger();
    test()->seed(AiAgentsSeeder::class);
});

afterEach(function (): void {
    app(TenantContext::class)->clear();
});

describe('BillingInvariants inv 6/46', function (): void {
    it('detector returns zero on a clean database slice', function (): void {
        expect(billingRunDetector(fn () => app(UnconsumedCompletedTaskDetector::class)->taskIds()))->toBe([])
            ->and(billingRunDetector(fn () => app(ConsumeWithoutReferenceDetector::class)->entryIds()))->toBe([]);
    });

    it('detector returns completed priced tasks missing credit_entry_id after the grace window', function (): void {
        $school = School::factory()->create();
        $account = ledgerAccount(balance: '100.0000');
        $taskId = (string) Str::uuid7();

        app(TenantContext::class)->runForSchool(
            schoolId: $school->id,
            operation: function () use ($school, $account, $taskId): void {
                $agentId = DB::table('ai_agents')->value('id');
                AiTask::factory()->create([
                    'id' => $taskId,
                    'agent_id' => $agentId,
                    'agent_code' => 'homework_check',
                    'school_id' => $school->id,
                    'status' => AiTaskStatus::Completed->value,
                    'credits_cost' => '2.0000',
                    'credit_account_id' => $account->id,
                    'credit_entry_id' => null,
                    'finished_at' => now()->subMinutes(10),
                ]);
            },
        );

        expect(billingRunDetector(fn () => app(UnconsumedCompletedTaskDetector::class)->taskIds()))->toBe([$taskId]);
    });

    it('detector returns consume rows without a reference', function (): void {
        $account = ledgerAccount(balance: '0.0000');
        $entryId = (string) Str::uuid7();

        billingRunDetector(function () use ($account, $entryId): void {
            app(CreditLedger::class)->grant(accountId: $account->id, amount: '10.0000', periodKey: '2026-09');
            $tail = ledgerChainTail(accountId: $account->id);
            DB::table('bil_credit_entries')->insert([
                'id' => $entryId,
                'account_id' => $account->id,
                'prev_entry_id' => $tail->id,
                'seq' => $tail->seq + 1,
                'delta' => '-1.0000',
                'balance_after' => '9.0000',
                'entry_type' => 'consume',
                'reference_type' => null,
                'reference_id' => null,
                'created_at' => now()->addSecond(),
            ]);
        });

        expect(billingRunDetector(fn () => app(ConsumeWithoutReferenceDetector::class)->entryIds()))->toBe([$entryId]);
    });

    it('rejects a second consume for the same reference through the partial unique index', function (): void {
        $account = ledgerAccount(balance: '20.0000');
        $referenceId = (string) Str::uuid7();

        billingRunDetector(function () use ($account, $referenceId): void {
            $ledger = app(CreditLedger::class);
            $ledger->grant(accountId: $account->id, amount: '20.0000', periodKey: '2026-09');
            $ledger->consume(
                accountId: $account->id,
                amount: '1.0000',
                referenceType: 'ai_tasks',
                referenceId: $referenceId,
            );
        });

        expect(fn () => billingRunDetector(fn () => app(CreditLedger::class)->consume(
            accountId: $account->id,
            amount: '1.0000',
            referenceType: 'ai_tasks',
            referenceId: $referenceId,
        )))->toThrow(UniqueConstraintViolationException::class);
    });

    it('rejects consume writes without a reference through AppendEntry', function (): void {
        $account = ledgerAccount(balance: '10.0000');

        billingRunDetector(fn () => app(CreditLedger::class)->grant(accountId: $account->id, amount: '10.0000', periodKey: '2026-09'));

        expect(fn () => billingRunDetector(fn () => app(CreditLedger::class)->consume(
            accountId: $account->id,
            amount: '1.0000',
            referenceType: '',
            referenceId: '',
        )))->toThrow(LogicException::class, 'Consume entries require a non-empty reference.');
    });
});
