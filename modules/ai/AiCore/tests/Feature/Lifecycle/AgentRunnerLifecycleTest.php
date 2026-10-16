<?php

declare(strict_types=1);

use AiCore\Application\Run\ConfirmAgentRun;
use AiCore\Contracts\AgentTaskReader;
use AiCore\Domain\Enums\AgentCode;
use AiCore\Domain\Enums\AiTaskStatus;
use AiCore\Domain\Events\AiTaskCompleted;
use AiCore\Domain\Models\AiRunIntent;
use AiCore\Domain\Models\AiTask;
use AiCore\Tests\Support\CommittedRunDatabase;
use AiCore\Tests\Support\UserRef;
use Edufy\Kernel\Events\DomainEvent;
use Edufy\Kernel\Events\EventBus;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Testing\ServiceTestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require_once __DIR__.'/support.php';

uses(ServiceTestCase::class, CommittedRunDatabase::class);

beforeEach(function (): void {
    seedAiDurableLifecycle();
});

afterEach(function (): void {
    app(TenantContext::class)->clear();
});

describe('AiTaskLifecycle AgentRunner', function (): void {
    it('returns the same task_id when rerunning on an active subject', function (): void {
        $school = aiLifecycleSchool();
        $subjectId = (string) Str::uuid7();
        $request = aiRunRequest(
            schoolId: $school->id,
            agentCode: AgentCode::HomeworkCheck->value,
            subjectType: 'jrn_submissions',
            subjectId: $subjectId,
        );

        $first = aiRunAgent($request);
        $second = aiRunAgent($request);

        expect($second->taskId)->toBe($first->taskId)
            ->and($second->reused)->toBeTrue();

        aiInSchool(
            schoolId: $school->id,
            operation: fn () => expect(AiTask::query()->count())->toBe(1),
        );
    });

    it('stores zero-cost seeded agents without a credit account', function (): void {
        $school = aiLifecycleSchool();

        $handle = aiRunAgent(aiRunRequest(
            schoolId: $school->id,
            agentCode: AgentCode::LessonSummary->value,
            subjectType: 'lsn_lessons',
        ));
        $handle = aiExecuteQueuedRun(schoolId: $school->id, handle: $handle);

        aiInSchool(schoolId: $school->id, operation: function () use ($handle): void {
            $task = AiTask::query()->findOrFail($handle->taskId);

            expect((float) $task->credits_cost)->toBe(0.0)
                ->and($task->credit_account_id)->toBeNull();
        });
    });

    it('records metering fields from the LLM result', function (): void {
        $school = aiLifecycleSchool();
        $handle = aiRunAgent(aiRunRequest(
            schoolId: $school->id,
            agentCode: AgentCode::LessonSummary->value,
            subjectType: 'lsn_lessons',
            input: ['prompt' => str_repeat('token', 20)],
        ));
        $handle = aiExecuteQueuedRun(schoolId: $school->id, handle: $handle);

        aiInSchool(schoolId: $school->id, operation: function () use ($handle): void {
            $task = AiTask::query()->findOrFail($handle->taskId);

            expect($task->model)->toBe('fake-llm')
                ->and($task->tokens_in)->toBeGreaterThan(0)
                ->and($task->tokens_out)->toBeGreaterThan(0)
                ->and($task->latency_ms)->toBe(1);
        });
    });

    it('rolls back a terminal transition and keeps the active subject slot intact', function (): void {
        $school = aiLifecycleSchool();
        $subjectId = (string) Str::uuid7();
        $teacher = UserRef::create();

        aiInSchool(
            schoolId: $school->id,
            operation: function () use ($school, $subjectId, $teacher): void {
                $handle = aiRunAgent(aiRunRequest(
                    schoolId: $school->id,
                    agentCode: AgentCode::HomeworkCheck->value,
                    subjectType: 'jrn_submissions',
                    subjectId: $subjectId,
                    initiatedBy: $teacher->id,
                ));
                $handle = aiExecuteQueuedRun(schoolId: $school->id, handle: $handle);

                $bus = app(EventBus::class);
                app()->instance(EventBus::class, new class($bus) implements EventBus
                {
                    public function __construct(private EventBus $bus) {}

                    public function publish(DomainEvent $event): void
                    {
                        if ($event instanceof AiTaskCompleted) {
                            throw new RuntimeException('outbox unavailable');
                        }

                        $this->bus->publish($event);
                    }
                });

                expect(fn () => app(ConfirmAgentRun::class)->confirm(
                    taskId: $handle->taskId,
                    actorId: $teacher->id,
                ))->toThrow(RuntimeException::class, 'outbox unavailable');

                $task = AiTask::query()->findOrFail($handle->taskId);
                expect($task->status)->toBe(AiTaskStatus::AwaitingConfirmation)
                    ->and(DB::table('carrier_outbox')->where('name', 'aicore.task.completed')->count())->toBe(0);

                $rerun = aiRunAgent(aiRunRequest(
                    schoolId: $school->id,
                    agentCode: AgentCode::HomeworkCheck->value,
                    subjectType: 'jrn_submissions',
                    subjectId: $subjectId,
                    initiatedBy: $teacher->id,
                ));

                expect($rerun->taskId)->toBe($handle->taskId)
                    ->and($rerun->reused)->toBeTrue();
            },
        );
    });

    it('exposes validated automatic output through the public reader after complete', function (): void {
        $school = aiLifecycleSchool();
        $handle = aiRunAgent(aiRunRequest(
            schoolId: $school->id,
            agentCode: AgentCode::LessonSummary->value,
            subjectType: 'lsn_lessons',
        ));
        $handle = aiExecuteQueuedRun(schoolId: $school->id, handle: $handle);

        aiInSchool(schoolId: $school->id, operation: function () use ($handle): void {
            $task = AiTask::query()->findOrFail($handle->taskId);
            $output = app(AgentTaskReader::class)->output(taskId: $handle->taskId);

            expect($task->status)->toBe(AiTaskStatus::Completed)
                ->and($handle->status)->toBe(AiTaskStatus::Completed->value)
                ->and($output)->toBeArray()
                ->and($output['preview'] ?? null)->toBe('stub')
                ->and($task->tokens_in)->toBeGreaterThan(0)
                ->and(AiRunIntent::query()->where('ai_run_intents.school_id', app(TenantContext::class)->key()->id)->where('task_id', $task->id)->exists())->toBeFalse()
                ->and(DB::table('ai_task_payloads')->where('ai_task_id', $handle->taskId)->count())->toBe(1);
        });
    });

    it('exposes prescreen output through the public reader without a confirmation status', function (): void {
        $school = aiLifecycleSchool();
        $handle = aiRunAgent(aiRunRequest(
            schoolId: $school->id,
            agentCode: AgentCode::Moderation->value,
            subjectType: 'msg_messages',
        ));
        $handle = aiExecuteQueuedRun(schoolId: $school->id, handle: $handle);

        aiInSchool(schoolId: $school->id, operation: function () use ($handle): void {
            $output = app(AgentTaskReader::class)->output(taskId: $handle->taskId);

            expect($handle->status)->toBe(AiTaskStatus::Completed->value)
                ->and(app(AgentTaskReader::class)->status(taskId: $handle->taskId))->toBe(AiTaskStatus::Completed->value)
                ->and($output)->toMatchArray(['verdict' => 'allow', 'labels' => []])
                ->and(AiTask::query()->findOrFail($handle->taskId)->tokens_in)->toBeGreaterThan(0);
        });
    });

    it('keeps confirmation-path output available before confirm and does not rewrite it or re-meter', function (): void {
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
            $reader = app(AgentTaskReader::class);
            $before = $reader->output(taskId: $handle->taskId);
            $taskBefore = AiTask::query()->findOrFail($handle->taskId);

            expect($handle->status)->toBe(AiTaskStatus::AwaitingConfirmation->value)
                ->and($before)->toBeArray()
                ->and(data_get($before, 'preview.ai_suggested_value'))->toBe('5')
                ->and($taskBefore->tokens_in)->toBeGreaterThan(0)
                ->and(AiRunIntent::query()->where('ai_run_intents.school_id', app(TenantContext::class)->key()->id)->where('task_id', $taskBefore->id)->exists())->toBeFalse();

            app(ConfirmAgentRun::class)->confirm(taskId: $handle->taskId, actorId: $teacher->id);

            $after = $reader->output(taskId: $handle->taskId);
            $taskAfter = AiTask::query()->findOrFail($handle->taskId);

            expect($after)->toBe($before)
                ->and($taskAfter->status)->toBe(AiTaskStatus::Completed)
                ->and($taskAfter->tokens_in)->toBe($taskBefore->tokens_in)
                ->and($taskAfter->tokens_out)->toBe($taskBefore->tokens_out)
                ->and(AiRunIntent::query()->where('ai_run_intents.school_id', app(TenantContext::class)->key()->id)->where('task_id', $taskAfter->id)->exists())->toBeFalse()
                ->and(DB::table('ai_task_payloads')->where('ai_task_id', $handle->taskId)->count())->toBe(1);
        });
    });
});
