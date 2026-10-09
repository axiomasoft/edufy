<?php

declare(strict_types=1);

use AiCore\Database\Seeders\AiAgentsSeeder;
use AiCore\Domain\Enums\AgentCode;
use AiCore\Domain\Enums\AiTaskStatus;
use AiCore\Domain\Models\AiTask;
use AiCore\Infrastructure\Detectors\CreditAccountXorViolationDetector;
use Edufy\Kernel\Tenancy\TenantContext;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use SchoolOrg\Domain\Models\School;

require_once dirname(__DIR__, 6).'/modules/ai/AiCore/tests/Feature/Lifecycle/support.php';
require_once __DIR__.'/support.php';

uses(RefreshDatabase::class)->group('BillingInvariants');

beforeEach(function (): void {
    seedBillingLedger();
    test()->seed(AiAgentsSeeder::class);
});

afterEach(function (): void {
    app(TenantContext::class)->clear();
});

describe('BillingInvariants inv 78', function (): void {
    it('detector returns zero on a clean database slice', function (): void {
        expect(billingRunDetector(fn () => app(CreditAccountXorViolationDetector::class)->taskIds()))->toBe([]);
    });

    it('detector returns rows that violate the paying-context CHECK', function (): void {
        $school = School::factory()->create();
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

        expect(billingRunDetector(fn () => app(CreditAccountXorViolationDetector::class)->taskIds()))->not->toBeEmpty();
    });

    it('rejects paid ai_tasks rows without credit_account_id at the database layer', function (): void {
        $agent = aiAgent(code: AgentCode::LessonSummary->value);

        expect(fn () => billingRunDetector(fn () => AiTask::factory()->create([
            'agent_id' => $agent->id,
            'agent_code' => $agent->code,
            'credits_cost' => 1,
            'credit_account_id' => null,
            'status' => AiTaskStatus::Completed->value,
        ])))->toThrow(QueryException::class);
    });
});
