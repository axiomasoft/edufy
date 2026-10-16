<?php

declare(strict_types=1);

use AiCore\Application\Jobs\SweepStaleRunsJob;
use AiCore\Application\Run\CancelAgentRun;
use AiCore\Application\Run\ConfirmAgentRun;
use AiCore\Application\Run\ExecuteRunExecution;
use AiCore\Application\Run\RejectAgentRun;
use AiCore\Application\Run\StartAgentRun;
use AiCore\Contracts\AgentRunner;
use AiCore\Contracts\LlmPort;
use AiCore\Contracts\LlmResult;
use AiCore\Domain\Enums\AgentCode;
use AiCore\Domain\Enums\AiTaskStatus;
use AiCore\Domain\Models\AiRunExecution;
use AiCore\Domain\Models\AiTask;
use AiCore\Tests\Support\CommittedRunDatabase;
use AiCore\Tests\Support\InteractiveWorld;
use AiCore\Tests\Support\LocalAuditRow;
use AiCore\Tests\Support\UserRef;
use Edufy\Kernel\StateMachine\StateMachinePort;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Testing\ServiceTestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

require_once __DIR__.'/support.php';

uses(ServiceTestCase::class, CommittedRunDatabase::class);

beforeEach(function (): void {
    seedAiDurableLifecycle();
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
        $handle = aiExecuteQueuedRun(schoolId: $school->id, handle: $handle);

        aiInSchool(schoolId: $school->id, operation: function () use ($handle): void {
            expect(AiTask::query()->findOrFail($handle->taskId)->status)->toBe(AiTaskStatus::Completed);
        });
    });

    it('passes task.start while dispatching a run', function (): void {
        $school = aiLifecycleSchool();
        $called = false;
        $llm = Mockery::mock(LlmPort::class);
        $llm->shouldReceive('complete')->once()->andReturnUsing(function (string $prompt) use (&$called): LlmResult {
            $called = true;
            expect(DB::transactionLevel())->toBe(0);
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

        $handle = aiRunAgent(aiRunRequest(
            schoolId: $school->id,
            agentCode: AgentCode::LessonSummary->value,
            subjectType: 'lsn_lessons',
        ));
        expect($called)->toBeFalse();
        aiExecuteQueuedRun(schoolId: $school->id, handle: $handle);
        expect($called)->toBeTrue();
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
        $handle = aiExecuteQueuedRun(schoolId: $school->id, handle: $handle);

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
        $handle = aiExecuteQueuedRun(schoolId: $school->id, handle: $handle);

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
        $handle = aiExecuteQueuedRun(schoolId: $school->id, handle: $handle);

        aiInSchool(
            schoolId: $school->id,
            operation: fn () => expect(AiTask::query()->findOrFail($handle->taskId)->status)->toBe(AiTaskStatus::Completed),
        );
    });

    it('passes task.complete from confirmed after teacher confirmation', function (): void {
        $school = aiLifecycleSchool();
        $teacher = UserRef::create();
        $handle = aiRunAgent(aiRunRequest(
            schoolId: $school->id,
            agentCode: AgentCode::HomeworkCheck->value,
            subjectType: 'jrn_submissions',
            initiatedBy: $teacher->id,
        ));
        $handle = aiExecuteQueuedRun(schoolId: $school->id, handle: $handle);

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

    it('keeps an unanswered provider attempt uncertain without replay or exposing its exception', function (): void {
        $school = aiLifecycleSchool();
        $llm = new class implements LlmPort
        {
            public int $calls = 0;

            public function complete(string $prompt, array $options = []): LlmResult
            {
                $this->calls++;
                throw new LogicException('private provider detail');
            }
        };
        app()->instance(LlmPort::class, $llm);
        $queued = aiRunAgent(aiRunRequest(schoolId: $school->id, agentCode: AgentCode::LessonSummary->value, subjectType: 'lsn_lessons'));
        expect($llm->calls)->toBe(0);
        $handle = aiExecuteQueuedRun(schoolId: $school->id, handle: $queued);
        aiInSchool($school->id, function () use ($school, $handle, $llm): void {
            $execution = AiRunExecution::query()->where('ai_run_executions.school_id', $school->id)->where('task_id', $handle->taskId)->firstOrFail();
            expect($execution->state)->toBe(AiRunExecution::UNCERTAIN)
                ->and($execution->reason)->toBe('provider_outcome_unknown')
                ->and(AiTask::query()->findOrFail($handle->taskId)->error)->toBeNull();
            app(ExecuteRunExecution::class)->execute($school->id, $execution->id);
            expect($llm->calls)->toBe(1);
        });
    });

    it('rejects a direct failure injection outside runner actions', function (): void {
        $school = aiLifecycleSchool();
        $task = aiCreateTask($school->id, ['status' => AiTaskStatus::Running->value]);
        aiInSchool($school->id, function () use ($task): void {
            expect(fn () => app(StateMachinePort::class)->fire(edge: 'task.fail', subjectType: 'ai_task', subjectId: $task->id, payload: ['error' => 'confirmed_failure']))
                ->toThrow(LogicException::class, 'Guard отклонил переход.');
            expect($task->fresh()->status)->toBe(AiTaskStatus::Running)->and($task->fresh()->error)->toBeNull();
        });
    });

    it('retains stale legacy work rather than manufacturing a timeout transition', function (): void {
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
            expect($swept)->toBe(0)
                ->and($task->fresh()->status)->toBe(AiTaskStatus::Running)
                ->and($task->fresh()->error)->toBeNull();
        });
    });

    it('passes task.confirm as part of teacher confirmation', function (): void {
        $school = aiLifecycleSchool();
        $teacher = UserRef::create();
        $handle = aiRunAgent(aiRunRequest(
            schoolId: $school->id,
            agentCode: AgentCode::HomeworkCheck->value,
            subjectType: 'jrn_submissions',
            initiatedBy: $teacher->id,
        ));
        $handle = aiExecuteQueuedRun(schoolId: $school->id, handle: $handle);

        aiInSchool(
            schoolId: $school->id,
            operation: fn () => app(ConfirmAgentRun::class)->confirm(taskId: $handle->taskId, actorId: $teacher->id),
        );

        aiInSchool(schoolId: $school->id, operation: function () use ($handle): void {
            $actions = LocalAuditRow::query()
                ->where('object_id', $handle->taskId)
                ->orderBy('id')
                ->pluck('action')
                ->all();

            expect($actions)->toContain('task.confirm', 'task.complete');
        });
    });

    it('passes task.reject from awaiting_confirmation', function (): void {
        $school = aiLifecycleSchool();
        $teacher = UserRef::create();
        $handle = aiRunAgent(aiRunRequest(
            schoolId: $school->id,
            agentCode: AgentCode::HomeworkCheck->value,
            subjectType: 'jrn_submissions',
            initiatedBy: $teacher->id,
        ));
        $handle = aiExecuteQueuedRun(schoolId: $school->id, handle: $handle);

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
        $teacher = UserRef::create();
        $handle = aiRunAgent(aiRunRequest(
            schoolId: $school->id,
            agentCode: AgentCode::HomeworkCheck->value,
            subjectType: 'jrn_submissions',
            initiatedBy: $teacher->id,
        ));
        $handle = aiExecuteQueuedRun(schoolId: $school->id, handle: $handle);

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
        $teacher = UserRef::create();
        $handle = aiRunAgent(aiRunRequest(
            schoolId: $school->id,
            agentCode: AgentCode::HomeworkCheck->value,
            subjectType: 'jrn_submissions',
            initiatedBy: $teacher->id,
        ));
        $handle = aiExecuteQueuedRun(schoolId: $school->id, handle: $handle);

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

it('denies rejecting another initiator proposal including after an idempotent rejection', function (): void {
    $school = aiLifecycleSchool();
    $teacher = UserRef::create();
    $other = UserRef::create();
    $task = aiCreateTask($school->id, ['status' => AiTaskStatus::AwaitingConfirmation->value, 'initiated_by' => $teacher->id]);
    aiInSchool($school->id, function () use ($teacher, $other, $task): void {
        expect(fn () => app(ConfirmAgentRun::class)->reject($task->id, $other->id, 'not owner'))->toThrow(ValidationException::class);
        expect($task->fresh()->status)->toBe(AiTaskStatus::AwaitingConfirmation);
        app(ConfirmAgentRun::class)->reject($task->id, $teacher->id, 'owner declined');
        expect(fn () => app(ConfirmAgentRun::class)->reject($task->id, $other->id, 'still not owner'))->toThrow(ValidationException::class);
        expect($task->fresh()->status)->toBe(AiTaskStatus::Rejected);
    });
});

it('lets the initiator reject after consent was revoked without accepting the proposal', function (): void {
    $school = aiLifecycleSchool();
    $teacher = UserRef::create();
    $student = UserRef::create();
    InteractiveWorld::world()->consent($teacher->id, $student->id, $school->id, 'personal_data', false);
    $task = aiCreateTask($school->id, ['status' => AiTaskStatus::AwaitingConfirmation->value, 'initiated_by' => $teacher->id, 'student_id' => $student->id]);
    aiInSchool($school->id, function () use ($teacher, $task): void {
        app(ConfirmAgentRun::class)->reject($task->id, $teacher->id, 'discard');
        expect($task->fresh()->status)->toBe(AiTaskStatus::Rejected)->and($task->fresh()->confirmed_at)->toBeNull();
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
