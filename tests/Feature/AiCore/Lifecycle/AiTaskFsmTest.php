<?php

declare(strict_types=1);

use AiCore\Application\Jobs\SweepStaleRunsJob;
use AiCore\Application\Run\CancelAgentRun;
use AiCore\Application\Run\ConfirmAgentRun;
use AiCore\Application\Run\RejectAgentRun;
use AiCore\Application\Run\StartAgentRun;
use AiCore\Contracts\AgentRunner;
use AiCore\Contracts\LlmPort;
use AiCore\Contracts\LlmResult;
use AiCore\Domain\Enums\AgentCode;
use AiCore\Domain\Enums\AiTaskStatus;
use AiCore\Domain\Models\AiTask;
use Identity\Domain\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Edufy\Kernel\StateMachine\StateMachinePort;
use Edufy\Kernel\Tenancy\TenantContext;
use Platform\Domain\Models\AuditLog;

require_once __DIR__.'/support.php';

uses(RefreshDatabase::class);

beforeEach(function (): void {
    seedAiTaskLifecycle();
});

afterEach(function (): void {
    app(TenantContext::class)->clear();
    app()->forgetInstance(LlmPort::class);
    app()->forgetInstance(AgentRunner::class);
    app()->forgetInstance(StartAgentRun::class);
});

describe('AiTaskLifecycle FSM legal edges', function (): void {
    it('passes task.create through AgentRunner', function (): void {
        $school = aiLifecycleSchool();
        $subjectId = (string) Str::uuid7();
        $handle = aiRunAgent(aiRunRequest(
            schoolId: $school->id,
            agentCode: AgentCode::LessonSummary->value,
            subjectType: 'lsn_lessons',
            subjectId: $subjectId,
        ));

        aiInSchool(schoolId: $school->id, operation: function () use ($handle): void {
            expect(AiTask::query()->findOrFail($handle->taskId)->status)->toBe(AiTaskStatus::Completed);
        });
    });

    it('passes task.start while dispatching a run', function (): void {
        $school = aiLifecycleSchool();
        $llm = Mockery::mock(LlmPort::class);
        $llm->shouldReceive('complete')->once()->andReturnUsing(function (string $prompt): LlmResult {
            expect(AiTask::query()->where('status', AiTaskStatus::Running->value)->exists())->toBeTrue();

            return new LlmResult(
                text: json_encode(['preview' => 'mid-run'], JSON_THROW_ON_ERROR),
                model: 'probe-model',
                tokensIn: 4,
                tokensOut: 8,
                latencyMs: 2,
            );
        });
        app()->forgetInstance(AgentRunner::class);
        app()->forgetInstance(StartAgentRun::class);
        app()->instance(LlmPort::class, $llm);

        aiRunAgent(aiRunRequest(
            schoolId: $school->id,
            agentCode: AgentCode::LessonSummary->value,
            subjectType: 'lsn_lessons',
        ));
    });

    it('passes task.cancel from queued', function (): void {
        $school = aiLifecycleSchool();
        $task = aiCreateTask(schoolId: $school->id, attributes: [
            'status' => AiTaskStatus::Queued->value,
            'subject_type' => 'lsn_lessons',
            'subject_id' => (string) Str::uuid7(),
        ]);

        aiInSchool(
            schoolId: $school->id,
            operation: fn () => app(CancelAgentRun::class)->execute(taskId: $task->id),
        );

        aiInSchool(
            schoolId: $school->id,
            operation: fn () => expect($task->fresh()->status)->toBe(AiTaskStatus::Cancelled),
        );
    });

    it('passes task.cancel from running', function (): void {
        $school = aiLifecycleSchool();
        $task = aiCreateTask(schoolId: $school->id, attributes: [
            'status' => AiTaskStatus::Running->value,
            'started_at' => now(),
            'subject_type' => 'lsn_lessons',
            'subject_id' => (string) Str::uuid7(),
        ]);

        aiInSchool(
            schoolId: $school->id,
            operation: fn () => app(CancelAgentRun::class)->execute(taskId: $task->id),
        );

        aiInSchool(
            schoolId: $school->id,
            operation: fn () => expect($task->fresh()->status)->toBe(AiTaskStatus::Cancelled),
        );
    });

    it('passes task.cancel from awaiting_confirmation', function (): void {
        $school = aiLifecycleSchool();
        $subjectId = (string) Str::uuid7();
        $handle = aiRunAgent(aiRunRequest(
            schoolId: $school->id,
            agentCode: AgentCode::HomeworkCheck->value,
            subjectType: 'jrn_submissions',
            subjectId: $subjectId,
        ));

        expect($handle->status)->toBe(AiTaskStatus::AwaitingConfirmation->value);

        aiInSchool(
            schoolId: $school->id,
            operation: fn () => app(CancelAgentRun::class)->execute(taskId: $handle->taskId),
        );

        aiInSchool(
            schoolId: $school->id,
            operation: fn () => expect(AiTask::query()->findOrFail($handle->taskId)->status)->toBe(AiTaskStatus::Cancelled),
        );
    });

    it('passes task.await_confirmation for homework_check', function (): void {
        $school = aiLifecycleSchool();
        $handle = aiRunAgent(aiRunRequest(
            schoolId: $school->id,
            agentCode: AgentCode::HomeworkCheck->value,
            subjectType: 'jrn_submissions',
            input: ['prompt' => 'probe lifecycle', 'confirm_required' => false],
        ));

        aiInSchool(
            schoolId: $school->id,
            operation: function () use ($handle): void {
                $task = AiTask::query()->findOrFail($handle->taskId);
                expect($task->status)->toBe(AiTaskStatus::AwaitingConfirmation)
                    ->and($task->confirm_required)->toBeTrue()
                    ->and($task->confirmed_at)->toBeNull();
            },
        );
    });

    it('passes task.complete from running when confirmation is not required', function (): void {
        $school = aiLifecycleSchool();
        $handle = aiRunAgent(aiRunRequest(
            schoolId: $school->id,
            agentCode: AgentCode::LessonSummary->value,
            subjectType: 'lsn_lessons',
        ));

        aiInSchool(
            schoolId: $school->id,
            operation: fn () => expect(AiTask::query()->findOrFail($handle->taskId)->status)->toBe(AiTaskStatus::Completed),
        );
    });

    it('passes task.complete from confirmed after teacher confirmation', function (): void {
        $school = aiLifecycleSchool();
        $teacher = User::factory()->create();
        $handle = aiRunAgent(aiRunRequest(
            schoolId: $school->id,
            agentCode: AgentCode::HomeworkCheck->value,
            subjectType: 'jrn_submissions',
            initiatedBy: $teacher->id,
        ));

        aiInSchool(
            schoolId: $school->id,
            operation: fn () => app(ConfirmAgentRun::class)->confirm(taskId: $handle->taskId, actorId: $teacher->id),
        );

        aiInSchool(schoolId: $school->id, operation: function () use ($handle, $teacher): void {
            $task = AiTask::query()->findOrFail($handle->taskId);
            expect($task->status)->toBe(AiTaskStatus::Completed)
                ->and($task->confirmed_by)->toBe($teacher->id);
        });
    });

    it('passes task.fail when LLM dispatch throws', function (): void {
        $school = aiLifecycleSchool();
        app()->forgetInstance(AgentRunner::class);
        app()->forgetInstance(StartAgentRun::class);
        app()->instance(LlmPort::class, new class implements LlmPort
        {
            public function complete(string $prompt, array $options = []): LlmResult
            {
                throw new LogicException('provider unavailable');
            }
        });

        expect(fn () => aiRunAgent(aiRunRequest(
            schoolId: $school->id,
            agentCode: AgentCode::LessonSummary->value,
            subjectType: 'lsn_lessons',
        )))->toThrow(LogicException::class);

        aiInSchool(schoolId: $school->id, operation: function (): void {
            $task = AiTask::query()->sole();
            expect($task->status)->toBe(AiTaskStatus::Failed)
                ->and($task->error)->toBe('provider unavailable');
        });
    });

    it('passes task.timeout through the stale-run sweep', function (): void {
        $school = aiLifecycleSchool();
        $task = aiCreateTask(schoolId: $school->id, attributes: [
            'status' => AiTaskStatus::Running->value,
            'started_at' => now()->subMinutes(30),
            'subject_type' => 'lsn_lessons',
            'subject_id' => (string) Str::uuid7(),
        ]);

        $swept = aiInSchool(
            schoolId: $school->id,
            operation: fn (): int => app(SweepStaleRunsJob::class)->sweep(schoolId: $school->id),
        );

        aiInSchool(schoolId: $school->id, operation: function () use ($swept, $task): void {
            expect($swept)->toBe(1)
                ->and($task->fresh()->status)->toBe(AiTaskStatus::Failed)
                ->and($task->fresh()->error)->toBe('timeout');
        });
    });

    it('passes task.confirm as part of teacher confirmation', function (): void {
        $school = aiLifecycleSchool();
        $teacher = User::factory()->create();
        $handle = aiRunAgent(aiRunRequest(
            schoolId: $school->id,
            agentCode: AgentCode::HomeworkCheck->value,
            subjectType: 'jrn_submissions',
        ));

        aiInSchool(
            schoolId: $school->id,
            operation: fn () => app(ConfirmAgentRun::class)->confirm(taskId: $handle->taskId, actorId: $teacher->id),
        );

        aiInSchool(schoolId: $school->id, operation: function () use ($handle): void {
            $actions = AuditLog::query()
                ->where('object_id', $handle->taskId)
                ->orderBy('id')
                ->pluck('action')
                ->all();

            expect($actions)->toContain('task.confirm', 'task.complete');
        });
    });

    it('passes task.reject from awaiting_confirmation', function (): void {
        $school = aiLifecycleSchool();
        $teacher = User::factory()->create();
        $handle = aiRunAgent(aiRunRequest(
            schoolId: $school->id,
            agentCode: AgentCode::HomeworkCheck->value,
            subjectType: 'jrn_submissions',
        ));

        aiInSchool(
            schoolId: $school->id,
            operation: fn () => app(RejectAgentRun::class)->execute(
                taskId: $handle->taskId,
                actorId: $teacher->id,
                reason: 'teacher declined',
            ),
        );

        aiInSchool(schoolId: $school->id, operation: function () use ($handle): void {
            $task = AiTask::query()->findOrFail($handle->taskId);
            expect($task->status)->toBe(AiTaskStatus::Rejected)
                ->and($task->rejected_reason)->toBe('teacher declined');
        });
    });

    it('treats a repeated task.reject as a no-op once already rejected', function (): void {
        $school = aiLifecycleSchool();
        $teacher = User::factory()->create();
        $handle = aiRunAgent(aiRunRequest(
            schoolId: $school->id,
            agentCode: AgentCode::HomeworkCheck->value,
            subjectType: 'jrn_submissions',
        ));

        aiInSchool(schoolId: $school->id, operation: function () use ($handle, $teacher): void {
            app(RejectAgentRun::class)->execute(
                taskId: $handle->taskId,
                actorId: $teacher->id,
                reason: 'teacher declined',
            );
            app(RejectAgentRun::class)->execute(
                taskId: $handle->taskId,
                actorId: $teacher->id,
                reason: 'teacher declined again',
            );

            $task = AiTask::query()->findOrFail($handle->taskId);
            expect($task->status)->toBe(AiTaskStatus::Rejected)
                ->and($task->rejected_reason)->toBe('teacher declined');
        });
    });

    it('rejects confirm after reject without leaving a confirmed status', function (): void {
        $school = aiLifecycleSchool();
        $teacher = User::factory()->create();
        $handle = aiRunAgent(aiRunRequest(
            schoolId: $school->id,
            agentCode: AgentCode::HomeworkCheck->value,
            subjectType: 'jrn_submissions',
        ));

        aiInSchool(schoolId: $school->id, operation: function () use ($handle, $teacher): void {
            app(RejectAgentRun::class)->execute(
                taskId: $handle->taskId,
                actorId: $teacher->id,
                reason: 'teacher declined',
            );

            expect(fn () => app(ConfirmAgentRun::class)->confirm(
                taskId: $handle->taskId,
                actorId: $teacher->id,
            ))->toThrow(ValidationException::class);

            expect(AiTask::query()->findOrFail($handle->taskId)->status)->toBe(AiTaskStatus::Rejected);
        });
    });
});

describe('AiTaskLifecycle FSM illegal transitions', function (): void {
    it('rejects awaiting_confirmation to completed bypassing confirmed', function (): void {
        $school = aiLifecycleSchool();
        $task = aiCreateTask(schoolId: $school->id, attributes: [
            'status' => AiTaskStatus::AwaitingConfirmation->value,
            'subject_type' => 'jrn_submissions',
            'subject_id' => (string) Str::uuid7(),
        ]);

        aiInSchool(
            schoolId: $school->id,
            operation: fn () => expect(fn () => app(StateMachinePort::class)->fire(
                edge: 'task.complete',
                subjectType: 'ai_task',
                subjectId: $task->id,
            ))->toThrow(LogicException::class, 'Ребро недоступно из текущего состояния.'),
        );
    });

    it('rejects crisis agent transition to awaiting_confirmation', function (): void {
        $school = aiLifecycleSchool();
        $task = aiCreateTask(schoolId: $school->id, attributes: [
            'agent_code' => AgentCode::Crisis->value,
            'confirm_required' => false,
            'status' => AiTaskStatus::Running->value,
            'started_at' => now(),
        ]);

        aiInSchool(
            schoolId: $school->id,
            operation: fn () => expect(fn () => app(StateMachinePort::class)->fire(
                edge: 'task.await_confirmation',
                subjectType: 'ai_task',
                subjectId: $task->id,
                payload: ['output' => ['risk' => 'high']],
            ))->toThrow(LogicException::class, 'Guard отклонил переход.'),
        );
    });

    it('rejects failed to running', function (): void {
        $school = aiLifecycleSchool();
        $task = aiCreateTask(schoolId: $school->id, attributes: [
            'status' => AiTaskStatus::Failed->value,
            'finished_at' => now(),
            'error' => 'timeout',
            'subject_type' => 'lsn_lessons',
            'subject_id' => (string) Str::uuid7(),
        ]);

        aiInSchool(
            schoolId: $school->id,
            operation: fn () => expect(fn () => app(StateMachinePort::class)->fire(
                edge: 'task.start',
                subjectType: 'ai_task',
                subjectId: $task->id,
            ))->toThrow(LogicException::class, 'Ребро недоступно из текущего состояния.'),
        );
    });
});
