<?php

declare(strict_types=1);

use AiCore\Application\Run\CompleteAgentRun;
use AiCore\Domain\Enums\AgentCode;
use AiCore\Domain\Enums\AiTaskStatus;
use AiCore\Domain\Models\AiTask;
use Billing\Contracts\CreditLedger;
use Billing\Contracts\CreditLedgerQuery;
use Billing\Domain\Models\CreditEntry;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require_once __DIR__.'/support.php';
require_once dirname(__DIR__, 6).'/modules/ai/AiCore/tests/Feature/Lifecycle/support.php';

uses(RefreshDatabase::class);

beforeEach(function (): void {
    seedAiTaskLifecycle();
    seedBillingLedger();
});

afterEach(function (): void {
    app(TenantContext::class)->clear();
});

describe('BillingLedger consume atomicity', function (): void {
    it('rolls back a consume when the surrounding transaction fails after append', function (): void {
        $account = ledgerAccount(balance: '0.0000');
        ledgerGrant(account: $account, amount: '20.0000');

        app(TenantContext::class)->runFor(TenantKey::platform(), function () use ($account): void {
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

            expect(CreditEntry::query()->where('account_id', $account->id)->where('entry_type', 'consume')->count())->toBe(0)
                ->and(CreditEntry::query()->where('account_id', $account->id)->count())->toBe(1);
        });
    });

    it('links a completed priced task from the canonical ledger only', function (): void {
        $school = aiLifecycleSchool();
        $account = ledgerAccount(balance: '0.0000');
        ledgerGrant(account: $account, amount: '20.0000');

        $task = aiCreateTask(schoolId: $school->id, attributes: [
            'status' => AiTaskStatus::Confirmed->value,
            'agent_code' => AgentCode::HomeworkCheck->value,
            'credit_account_id' => $account->id,
            'credits_cost' => '3.0000',
            'subject_type' => 'jrn_submissions',
            'subject_id' => (string) Str::uuid7(),
        ]);

        aiInSchool(
            schoolId: $school->id,
            operation: fn () => app(CompleteAgentRun::class)->execute(taskId: $task->id),
        );

        aiInSchool(schoolId: $school->id, operation: function () use ($task, $account): void {
            $fresh = AiTask::query()->findOrFail($task->id);
            expect($fresh->status)->toBe(AiTaskStatus::Completed);
            $entryId = app(CreditLedgerQuery::class)->consumeEntryId(referenceType: $fresh->getMorphClass(), referenceId: $fresh->id);
            expect($entryId)->not->toBeNull();

            app(TenantContext::class)->runFor(TenantKey::platform(),
                fn () => expect(CreditEntry::query()->whereKey($entryId)->value('account_id'))->toBe($account->id),
            );
        });
    });
});
