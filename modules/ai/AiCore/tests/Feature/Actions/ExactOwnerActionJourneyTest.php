<?php

declare(strict_types=1);

use AiCore\Application\Actions\ConfirmedActionEffectOrchestrator;
use AiCore\Contracts\Actions\ConfirmedActionEffectPort;
use AiCore\Domain\Enums\AiTaskStatus;
use AiCore\Domain\Models\AiAgent;
use AiCore\Domain\Models\AiTask;
use AiCore\Domain\Models\AiTaskPayload;
use AiCore\Tests\Support\CommittedRunDatabase;
use AiCore\Tests\Support\SchoolRef;
use AiCore\Tests\Support\SyntheticP10ActionsWitnesses;
use AiCore\Tests\Support\UserRef;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Testing\ServiceTestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

uses(ServiceTestCase::class, CommittedRunDatabase::class);

afterEach(function (): void {
    app(TenantContext::class)->clear();
});

it('dispatches, replays, reconciles lost commits, and revokes confirmed Action downstream effects on guarded PG16 while preserving ai_tasks.output', function (): void {
    $school = SchoolRef::create();
    $actor = UserRef::create();
    $witness = new SyntheticP10ActionsWitnesses;
    app()->instance(ConfirmedActionEffectPort::class, $witness);

    app(TenantContext::class)->runFor(new TenantKey('school', $school->id), function () use ($school, $actor, $witness): void {
        $agent = AiAgent::factory()->create([
            'code' => 'p10_exact_action_' . Str::lower(Str::random(8)),
        ]);
        $task = AiTask::factory()->create([
            'school_id' => $school->id,
            'agent_id' => $agent->id,
            'initiated_by' => $actor->id,
            'status' => AiTaskStatus::Completed,
        ]);
        $payload = AiTaskPayload::factory()->create([
            'ai_task_id' => $task->id,
            'input' => ['prompt' => 'Сформировать повестку собрания 9А'],
            'output' => ['agenda_proposal' => 'План собрания 9А'],
        ]);

        $queuedTask = AiTask::factory()->create([
            'school_id' => $school->id,
            'agent_id' => $agent->id,
            'initiated_by' => $actor->id,
            'status' => AiTaskStatus::AwaitingConfirmation,
        ]);

        $orchestrator = app(ConfirmedActionEffectOrchestrator::class);

        // Inside-transaction call must fail closed before external IO
        DB::transaction(function () use ($orchestrator, $school, $task, $actor): void {
            expect(fn () => $orchestrator->dispatchConfirmedEffect(
                schoolId: $school->id,
                actionId: 'act-pg16-tx',
                taskId: (string) $task->id,
                operationId: (string) Str::uuid7(),
                ownerContour: 'school.process',
                targetObjectId: 'proc-pg16-1',
                actorId: $actor->id,
                proposalDigest: 'sha256:pg16-tx',
                confirmedPayload: ['agenda' => 'План собрания 9А'],
            ))->toThrow(DomainException::class, 'CONFIRMED_ACTION_EFFECT_REQUIRES_NO_ENCLOSING_TRANSACTION');
        });

        // Unconfirmed task must be refused
        expect(fn () => $orchestrator->dispatchConfirmedEffect(
            schoolId: $school->id,
            actionId: 'act-pg16-unconfirmed',
            taskId: (string) $queuedTask->id,
            operationId: (string) Str::uuid7(),
            ownerContour: 'school.process',
            targetObjectId: 'proc-pg16-1',
            actorId: $actor->id,
            proposalDigest: 'sha256:pg16-unconfirmed',
            confirmedPayload: ['agenda' => 'Неподтверждённый черновик'],
        ))->toThrow(DomainException::class, 'CONFIRMED_ACTION_REQUIRES_ATTESTED_COMPLETED_TASK');

        $opId = (string) Str::uuid7();
        $first = $orchestrator->dispatchConfirmedEffect(
            schoolId: $school->id,
            actionId: 'act-pg16-1',
            taskId: (string) $task->id,
            operationId: $opId,
            ownerContour: 'school.process',
            targetObjectId: 'proc-pg16-1',
            actorId: $actor->id,
            proposalDigest: 'sha256:pg16-1',
            confirmedPayload: ['agenda' => 'План собрания 9А'],
        );
        $replayed = $orchestrator->dispatchConfirmedEffect(
            schoolId: $school->id,
            actionId: 'act-pg16-1',
            taskId: (string) $task->id,
            operationId: $opId,
            ownerContour: 'school.process',
            targetObjectId: 'proc-pg16-1',
            actorId: $actor->id,
            proposalDigest: 'sha256:pg16-1',
            confirmedPayload: ['agenda' => 'План собрания 9А'],
        );

        expect($first->effectStatus)->toBe('applied')
            ->and($first->replayed)->toBeFalse()
            ->and($replayed->replayed)->toBeTrue()
            ->and($payload->fresh()?->output)->toBe(['agenda_proposal' => 'План собрания 9А']);

        // Lost-commit recovery
        $lostOpId = (string) Str::uuid7();
        $witness->seedLostCommitEffect(
            schoolId: $school->id,
            actionId: 'act-pg16-lost',
            taskId: (string) $task->id,
            operationId: $lostOpId,
            ownerContour: 'school.process',
            targetObjectId: 'proc-pg16-lost',
            actorId: $actor->id,
            proposalDigest: 'sha256:pg16-lost',
            ownerPayload: ['recovered' => true],
        );
        $recovered = $orchestrator->reconcileEffect(
            schoolId: $school->id,
            actionId: 'act-pg16-lost',
            taskId: (string) $task->id,
            operationId: $lostOpId,
            ownerContour: 'school.process',
            targetObjectId: 'proc-pg16-lost',
        );
        expect($recovered->recoveredFromLostCommit)->toBeTrue();

        // Revoke without mutating ai_tasks.output
        $revoked = $orchestrator->revokeEffect(
            schoolId: $school->id,
            actionId: 'act-pg16-1',
            taskId: (string) $task->id,
            operationId: (string) Str::uuid7(),
            ownerContour: 'school.process',
            targetObjectId: 'proc-pg16-1',
            actorId: $actor->id,
            reason: 'Отмена действия до утверждения директором',
        );
        expect($revoked->effectStatus)->toBe('revoked')
            ->and($payload->fresh()?->output)->toBe(['agenda_proposal' => 'План собрания 9А']);
    });
});
