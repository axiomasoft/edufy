<?php

declare(strict_types=1);

use AiCore\Application\Ports\Commerce\CreditGate;
use AiCore\Application\Ports\Commerce\CreditGateSubject;
use AiCore\Domain\Enums\AgentCode;
use AiCore\Domain\Enums\AiTaskStatus;
use AiCore\Domain\Models\AiTask;
use AiCore\Infrastructure\Detectors\CreditAccountXorViolationDetector;
use Billing\Infrastructure\Gate\CreditGateService;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require_once __DIR__.'/../Lifecycle/support.php';

uses(RefreshDatabase::class)->group('AiCoreInvariants');

beforeEach(function (): void {
    seedAiTaskLifecycle();
});

afterEach(function (): void {
    app(TenantContext::class)->clear();
});

describe('AiCoreInvariants inv 46/48', function (): void {
    it('частично: денежное плечо — P9 detector returns zero on a clean database slice', function (): void {
        expect(aiRunDetector(fn () => app(CreditAccountXorViolationDetector::class)->taskIds()))->toBe([]);
    });

    it('detector returns rows that violate the paying-context CHECK', function (): void {
        $school = aiLifecycleSchool();
        $agent = aiAgent(code: AgentCode::HomeworkCheck->value);

        aiInSchool(schoolId: $school->id, operation: function () use ($school, $agent): void {
            DB::statement('ALTER TABLE ai_tasks DROP CONSTRAINT IF EXISTS ai_tasks_credit_account_xor');
            AiTask::factory()->create([
                'id' => (string) Str::uuid7(),
                'agent_id' => $agent->id,
                'agent_code' => $agent->code,
                'school_id' => $school->id,
                'status' => AiTaskStatus::Completed->value,
                'credits_cost' => 5,
                'credit_account_id' => null,
                'confirm_required' => true,
                'estimate' => 0,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        });

        expect(aiRunDetector(fn () => app(CreditAccountXorViolationDetector::class)->taskIds()))->not->toBeEmpty();
    });

    it('rejects paid ai_tasks rows without credit_account_id at the database layer', function (): void {
        $agent = aiAgent(code: AgentCode::LessonSummary->value);

        expect(fn () => app(TenantContext::class)->runFor(TenantKey::platform(), fn () => AiTask::factory()->create([
            'agent_id' => $agent->id,
            'agent_code' => $agent->code,
            'credits_cost' => 1,
            'credit_account_id' => null,
            'status' => AiTaskStatus::Completed->value,
        ])))->toThrow(QueryException::class);
    });

    it('uses the priced CreditGate contract without an unpriced fallback', function (): void {
        $school = aiLifecycleSchool();

        aiInSchool(schoolId: $school->id, operation: function () use ($school): void {
            expect(app(CreditGate::class))->toBeInstanceOf(CreditGateService::class);

            $decision = app(CreditGate::class)->reserve(
                subject: new CreditGateSubject(schoolId: $school->id),
                agentCode: AgentCode::LessonSummary->value,
                estimate: '1.0000',
            );

            expect($decision->isDenied())->toBeTrue()
                ->and($decision->reason)->toBe('no_account');
        });
    });
});
