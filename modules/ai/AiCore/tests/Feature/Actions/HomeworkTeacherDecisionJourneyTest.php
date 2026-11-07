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
use Illuminate\Support\Str;

uses(ServiceTestCase::class, CommittedRunDatabase::class);

afterEach(function (): void {
    app(TenantContext::class)->clear();
});

it('qualifies H07 in AiCore on guarded PG16 by ensuring confirmed homework actions never infer official grades and preserve immutable ai_tasks.output', function (): void {
    $school = SchoolRef::create();
    $teacher = UserRef::create();
    $witness = new SyntheticP10ActionsWitnesses;
    app()->instance(ConfirmedActionEffectPort::class, $witness);

    app(TenantContext::class)->runFor(new TenantKey('school', $school->id), function () use ($school, $teacher): void {
        $agent = AiAgent::factory()->create([
            'code' => 'p10_hw_decision_' . Str::lower(Str::random(8)),
        ]);
        $task = AiTask::factory()->create([
            'school_id' => $school->id,
            'agent_id' => $agent->id,
            'initiated_by' => $teacher->id,
            'status' => AiTaskStatus::Completed,
        ]);
        $payload = AiTaskPayload::factory()->create([
            'ai_task_id' => $task->id,
            'input' => ['submission_text' => 'D = b^2 - 4ac'],
            'output' => [
                'suggested_value' => '5',
                'feedback' => 'Верно применена формула дискриминанта',
            ],
        ]);

        $orchestrator = app(ConfirmedActionEffectOrchestrator::class);

        expect(fn () => $orchestrator->dispatchConfirmedEffect(
            schoolId: $school->id,
            actionId: 'act-hw-pg16-bad',
            taskId: (string) $task->id,
            operationId: (string) Str::uuid7(),
            ownerContour: 'journal.homework',
            targetObjectId: (string) Str::uuid7(),
            actorId: $teacher->id,
            proposalDigest: 'sha256:hw-pg16-bad',
            confirmedPayload: [
                'suggested_value' => '5',
                'auto_record_official_mark' => true,
            ],
        ))->toThrow(DomainException::class, 'H07_SINGLE_ACTION_APPROVAL_CANNOT_INFER_OFFICIAL_GRADE');

        $receipt = $orchestrator->dispatchConfirmedEffect(
            schoolId: $school->id,
            actionId: 'act-hw-pg16-ok',
            taskId: (string) $task->id,
            operationId: (string) Str::uuid7(),
            ownerContour: 'journal.homework',
            targetObjectId: (string) Str::uuid7(),
            actorId: $teacher->id,
            proposalDigest: 'sha256:hw-pg16-ok',
            confirmedPayload: [
                'suggested_value' => '5',
                'summary' => 'AI рекомендует 5, решение за учителем (H07)',
                'official_mark_id' => 'forged-mark-id',
            ],
        );

        expect($receipt->effectStatus)->toBe('applied')
            ->and($receipt->officialGradeInferred)->toBeFalse()
            ->and($receipt->ownerEffectPayload['requires_distinct_teacher_decision_h07'] ?? false)->toBeTrue()
            ->and($receipt->ownerEffectPayload)->not->toHaveKey('official_mark_id')
            ->and($payload->fresh()?->output)->toEqual([
                'feedback' => 'Верно применена формула дискриминанта',
                'suggested_value' => '5',
            ]);
    });
});
