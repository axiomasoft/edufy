<?php

declare(strict_types=1);

use AiCore\Application\Ports\Commerce\CommerceReservations;
use AiCore\Application\Run\RunIntentGate;
use AiCore\Domain\Enums\AiTaskStatus;
use AiCore\Domain\Models\AiRunIntent;
use AiCore\Domain\Models\AiTask;
use AiCore\Infrastructure\Detectors\CreditAccountXorViolationDetector;
use AiCore\Infrastructure\Unavailable\CommerceReservationsUnavailable;
use AiCore\Tests\Support\CommittedRunDatabase;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Testing\ServiceTestCase;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

require_once __DIR__.'/../Lifecycle/support.php';

uses(ServiceTestCase::class, CommittedRunDatabase::class)->group('AiCoreInvariants');

beforeEach(fn () => seedAiTaskLifecycle());
afterEach(fn () => app(TenantContext::class)->clear());

it('finds no paying-context violation in a clean native school', function (): void {
    $school = aiLifecycleSchool();
    expect(aiInSchool($school->id, fn () => app(CreditAccountXorViolationDetector::class)->taskIds()))->toBe([]);
});

it('detects an injected missing payment reference while accepting an opaque durable reservation', function (): void {
    $school = aiLifecycleSchool();
    aiInSchool($school->id, function () use ($school): void {
        DB::beginTransaction();
        try {
            DB::statement('ALTER TABLE ai_tasks DROP CONSTRAINT ai_tasks_credit_account_xor');
            $invalid = aiCreateTask($school->id, ['credits_cost' => '5.0000', 'credit_account_id' => null, 'reservation_id' => null]);
            aiCreateTask($school->id, ['credits_cost' => '5.0000', 'credit_account_id' => null, 'reservation_id' => (string) Str::uuid7()]);
            expect(app(CreditAccountXorViolationDetector::class)->taskIds())->toBe([$invalid->id]);
        } finally {
            // PostgreSQL transactional DDL restores the real CHECK as well as the injected invalid row.
            DB::rollBack();
        }
    });
});

it('rejects a paid native task with neither account nor reservation through the real CHECK', function (): void {
    $school = aiLifecycleSchool();
    expect(fn () => aiInSchool($school->id, fn () => DB::transaction(fn () => aiCreateTask($school->id, [
        'credits_cost' => '1.0000', 'credit_account_id' => null, 'reservation_id' => null,
    ]))))->toThrow(QueryException::class);
});

it('keeps a valid reservation-backed task outside another schools detector slice', function (): void {
    $school = aiLifecycleSchool();
    $foreign = aiLifecycleSchool();
    $task = aiCreateTask($school->id, ['status' => AiTaskStatus::Queued, 'credits_cost' => '1.0000',
        'credit_account_id' => null, 'reservation_id' => (string) Str::uuid7()]);
    expect(aiInSchool($school->id, fn () => app(CreditAccountXorViolationDetector::class)->taskIds()))->toBe([])
        ->and(aiInSchool($foreign->id, fn () => AiTask::query()->whereKey($task->id)->exists()))->toBeFalse();
});

it('requires configured durable Commerce admission without a legacy or unpriced fallback', function (): void {
    $school = aiLifecycleSchool();
    app()->instance(CommerceReservations::class, new CommerceReservationsUnavailable);
    app()->forgetInstance(RunIntentGate::class);
    aiInSchool($school->id, function () use ($school): void {
        expect(fn () => app(RunIntentGate::class)->admit(schoolId: $school->id, agentCode: 'lesson_summary', estimate: '1.0000'))
            ->toThrow(ValidationException::class);
        $intent = AiRunIntent::query()->where('ai_run_intents.school_id', $school->id)->sole();
        expect($intent->state)->toBe(AiRunIntent::UNKNOWN)->and($intent->reservation_id)->toBeNull()->and($intent->task_id)->toBeNull()
            ->and(AiTask::query()->count())->toBe(0);
    });
});
