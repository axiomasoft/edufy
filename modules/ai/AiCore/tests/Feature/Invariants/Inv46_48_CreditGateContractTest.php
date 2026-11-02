<?php

declare(strict_types=1);

use AiCore\Application\Ports\Commerce\CommerceReservations;
use AiCore\Application\Run\RunIntentGate;
use AiCore\Contracts\HomeworkIntegrityScan;
use AiCore\Domain\Enums\AiTaskStatus;
use AiCore\Domain\Models\AiRunIntent;
use AiCore\Domain\Models\AiTask;
use AiCore\Infrastructure\Detectors\CreditAccountXorViolationDetector;
use AiCore\Infrastructure\Detectors\PartialConsumeLedgerDetector;
use AiCore\Infrastructure\Detectors\UnconfirmedDomainAttestationDetector;
use AiCore\Infrastructure\Unavailable\CommerceReservationsUnavailable;
use AiCore\Tests\Support\CommittedRunDatabase;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Runtime\ServiceCatalog;
use Edufy\Testing\ServiceTestCase;
use Edufy\Testing\TestResourceGuard;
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

/** Enable only AI-local reads in a run-owned catalog; never boot Commerce or Journal. */
function withLocalCreditDetector(string $capability, callable $check): void
{
    $catalog = ServiceCatalog::read('capabilities.json');
    if (($catalog['capabilities'][$capability]['available'] ?? null) === true) {
        $check();

        return;
    }
    expect($catalog['capabilities'][$capability]['available'])->toBeFalse();
    $catalog['capabilities'][$capability] = ['available' => true, 'owner' => 'ai', 'reason' => 'AI-owned task scan with explicit opaque owner facts'];
    $temporary = TestResourceGuard::storageRoot().'/credit-detector-'.bin2hex(random_bytes(4));
    mkdir($temporary.'/bootstrap/catalog', 0700, true);
    foreach (['modules.json', 'data-ownership.json'] as $file) {
        file_put_contents($temporary.'/bootstrap/catalog/'.$file, json_encode(ServiceCatalog::read($file), JSON_THROW_ON_ERROR));
    }
    file_put_contents($temporary.'/bootstrap/catalog/capabilities.json', json_encode($catalog, JSON_THROW_ON_ERROR));
    $previous = base_path();
    try {
        app()->setBasePath($temporary);
        $check();
    } finally {
        app()->setBasePath($previous);
    }
}

it('detects the original priced terminal failure without importing Commerce tables', function (): void {
    $school = aiLifecycleSchool();
    withLocalCreditDetector('ai.infrastructure.detectors.partialconsumeledgerdetector.taskIds', function () use ($school): void {
        expect(aiRunDetector(fn () => app(PartialConsumeLedgerDetector::class)->taskIds()))->toBe([]);
        // The account is an opaque owner reference, not a locally constructed Billing model.
        $failed = aiCreateTask($school->id, ['status' => AiTaskStatus::Failed, 'finished_at' => now(),
            'error' => 'provider', 'credits_cost' => '2.0000', 'credit_account_id' => (string) Str::uuid7()]);
        aiCreateTask($school->id, ['status' => AiTaskStatus::Failed, 'finished_at' => now(), 'credits_cost' => '0.0000']);
        aiCreateTask($school->id, ['status' => AiTaskStatus::Completed, 'finished_at' => now(),
            'credits_cost' => '2.0000', 'credit_account_id' => (string) Str::uuid7()]);
        expect(aiRunDetector(fn () => app(PartialConsumeLedgerDetector::class)->taskIds()))->toBe([$failed->id]);
    });
    expect(DB::selectOne("SELECT to_regclass('bil_credit_accounts') AS relation")->relation)->toBeNull();
});

it('detects both unconfirmed domain row types from explicit owner pairs and real local task states', function (): void {
    $school = aiLifecycleSchool();
    $scan = new class implements HomeworkIntegrityScan
    {
        public array $marks = [];

        public array $submissions = [];

        public function aiConfirmedMarksWithTask(): array
        {
            return $this->marks;
        }

        public function returnedSubmissionsWithTask(): array
        {
            return $this->submissions;
        }

        public function returnedSubmissionIdsMissingMark(): array
        {
            throw new LogicException('Not used by this detector.');
        }

        public function brokenAiConfirmedMarkIds(): array
        {
            throw new LogicException('Not used by this detector.');
        }
    };
    withLocalCreditDetector('ai.infrastructure.detectors.unconfirmeddomainattestationdetector.unattestedIds', function () use ($school, $scan): void {
        $detector = new UnconfirmedDomainAttestationDetector($scan);
        aiInSchool($school->id, function () use ($school, $scan, $detector): void {
            expect($detector->markIds())->toBe([])->and($detector->submissionIds())->toBe([]);
            $awaiting = aiCreateTask($school->id, ['status' => AiTaskStatus::AwaitingConfirmation]);
            $completed = aiCreateTask($school->id, ['status' => AiTaskStatus::Completed, 'finished_at' => now()]);
            $mark = (string) Str::uuid7();
            $submission = (string) Str::uuid7();
            $scan->marks = [['id' => $mark, 'ai_task_id' => $awaiting->id], ['id' => (string) Str::uuid7(), 'ai_task_id' => $completed->id]];
            $scan->submissions = [['id' => $submission, 'ai_task_id' => $awaiting->id], ['id' => (string) Str::uuid7(), 'ai_task_id' => $completed->id]];
            expect($detector->markIds())->toBe([$mark])->and($detector->submissionIds())->toBe([$submission]);
        });
    });
    expect(DB::selectOne("SELECT to_regclass('jrn_marks') AS relation")->relation)->toBeNull()
        ->and(DB::selectOne("SELECT to_regclass('jrn_submissions') AS relation")->relation)->toBeNull();
});
