<?php

declare(strict_types=1);

namespace AiCore\Application\Dictation;

use AiCore\Application\Run\CompleteAgentRun;
use AiCore\Application\Run\ConfirmAgentRun;
use AiCore\Application\Run\RunPaymentGuard;
use AiCore\Contracts\TaskConfirmation;
use AiCore\Domain\Dictation\DictationRouteUnavailable;
use AiCore\Domain\Enums\TchReportStatus;
use AiCore\Domain\Models\AiTask;
use AiCore\Domain\Models\AiTaskPayload;
use AiCore\Domain\Models\TchReport;
use Edufy\Kernel\StateMachine\StateMachinePort;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\Composition\RuntimeOwnerAdmission;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final readonly class ConfirmDictation
{
    public function __construct(
        private StateMachinePort|false|null $machines = null,
        private CompleteAgentRun|false|null $complete = null,
        private TaskConfirmation|false|null $confirmation = null,
        private TenantContext|false|null $tenant = null,
    ) {}

    public function confirm(
        string $taskId,
        string $actorId,
        ?string $routeTo = null,
        ?string $text = null,
        ?string $kind = null,
        ?string $studentId = null,
    ): void {
        RuntimeOwnerAdmission::requireFor('ai.application.dictation.confirmdictation.confirm', 'ai');
        DB::transaction(function () use ($taskId, $actorId, $routeTo, $text, $kind): void {
            $task = AiTask::query()->whereKey($taskId)->lockForUpdate()->firstOrFail();
            TenantKey::assertColumn(RuntimeOwnerAdmission::resolveCollaborator($this->tenant, TenantContext::class), $task->school_id);
            if ($routeTo !== null && $routeTo !== 'tch_reports') {
                throw new DictationRouteUnavailable(route: $routeTo);
            }
            app(ConfirmAgentRun::class)->assertAcceptanceAllowed($task, $actorId);
            app(RunPaymentGuard::class)->assertCaptured($task);
            $payload = AiTaskPayload::query()->where('ai_task_id', $taskId)->firstOrFail();
            $output = is_array($payload->output) ? $payload->output : [];
            $input = $payload->input;
            $draft = is_array($output['structured_draft'] ?? null) ? $output['structured_draft'] : [];
            $route = $routeTo ?? (is_string($output['route_to'] ?? null) ? $output['route_to'] : '');
            $body = $text ?? (is_string($draft['text'] ?? null) ? $draft['text'] : '');
            $resolvedKind = $kind ?? (is_string($draft['kind'] ?? null) ? $draft['kind'] : null);

            if (! in_array($route, ['tch_reports', 'jrn_behavior_notes', 'soc_posts'], true)) {
                throw ValidationException::withMessages(['route_to' => ['Неизвестный маршрут диктовки.']]);
            }
            if (trim($body) === '') {
                throw ValidationException::withMessages(['text' => ['Текст диктовки пуст.']]);
            }
            if ($route !== 'tch_reports') {
                // Foreign product truth is accepted by an owner command, outside the AI transaction.
                throw new DictationRouteUnavailable(route: $route);
            }

            RuntimeOwnerAdmission::resolveCollaborator($this->machines, StateMachinePort::class)->fire(
                edge: 'task.confirm',
                subjectType: 'ai_task',
                subjectId: $taskId,
                actorId: $actorId,
                payload: ['confirmed_by' => $actorId],
            );

            if ($route === 'tch_reports') {
                TchReport::query()->create([
                    'school_id' => $task->school_id,
                    'author_id' => $actorId,
                    'kind' => $resolvedKind ?? 'lesson_report',
                    'source' => 'dictated',
                    'raw_transcript' => is_string($input['transcript'] ?? null) ? $input['transcript'] : null,
                    'content_text' => $body,
                    'content_json' => ['text' => $body],
                    'status' => TchReportStatus::Final->value,
                    'ai_task_id' => $taskId,
                ]);
            }

            RuntimeOwnerAdmission::resolveCollaborator($this->complete, CompleteAgentRun::class)->execute(taskId: $taskId, actorId: $actorId);
        });
    }

    public function reject(string $taskId, string $actorId, string $reason): void
    {
        RuntimeOwnerAdmission::resolveCollaborator($this->confirmation, TaskConfirmation::class)->reject(taskId: $taskId, actorId: $actorId, reason: $reason);
    }
}
