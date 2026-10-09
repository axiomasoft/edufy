<?php

declare(strict_types=1);

namespace AiCore\Application\Dictation;

use AiCore\Application\Run\CompleteAgentRun;
use AiCore\Contracts\DictatedBehaviorNotePort;
use AiCore\Contracts\TaskConfirmation;
use AiCore\Domain\Dictation\DictationRouteUnavailable;
use AiCore\Domain\Enums\TchReportStatus;
use AiCore\Domain\Models\AiTask;
use AiCore\Domain\Models\AiTaskPayload;
use AiCore\Domain\Models\TchReport;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Edufy\Kernel\StateMachine\StateMachinePort;
use Edufy\Kernel\Tenancy\TenantContext;

final readonly class ConfirmDictation
{
    public function __construct(
        private StateMachinePort|false|null $machines = null,
        private CompleteAgentRun|false|null $complete = null,
        private TaskConfirmation|false|null $confirmation = null,
        private DictatedBehaviorNotePort|false|null $behaviorNotes = null,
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
        \AiCore\Infrastructure\Composition\OwnerAdmission::require('ai.application.dictation.confirmdictation.confirm');
        DB::transaction(function () use ($taskId, $actorId, $routeTo, $text, $kind, $studentId): void {
            $task = AiTask::query()->whereKey($taskId)->lockForUpdate()->firstOrFail();
            \AiCore\Infrastructure\Composition\OwnerAdmission::resolve($this->tenant, TenantContext::class)->assertSchool($task->school_id);
            $payload = AiTaskPayload::query()->where('ai_task_id', $taskId)->firstOrFail();
            $output = is_array($payload->output) ? $payload->output : [];
            $input = $payload->input;
            $draft = is_array($output['structured_draft'] ?? null) ? $output['structured_draft'] : [];
            $route = $routeTo ?? (is_string($output['route_to'] ?? null) ? $output['route_to'] : '');
            $body = $text ?? (is_string($draft['text'] ?? null) ? $draft['text'] : '');
            $resolvedKind = $kind ?? (is_string($draft['kind'] ?? null) ? $draft['kind'] : null);
            $resolvedStudent = $studentId ?? (is_string($input['student_id'] ?? null) ? $input['student_id'] : null);

            if (! in_array($route, ['tch_reports', 'jrn_behavior_notes', 'soc_posts'], true)) {
                throw ValidationException::withMessages(['route_to' => ['Неизвестный маршрут диктовки.']]);
            }
            if (trim($body) === '') {
                throw ValidationException::withMessages(['text' => ['Текст диктовки пуст.']]);
            }
            if ($route === 'soc_posts') {
                throw new DictationRouteUnavailable(route: 'soc_posts');
            }

            \AiCore\Infrastructure\Composition\OwnerAdmission::resolve($this->machines, \Edufy\Kernel\StateMachine\StateMachinePort::class)->fire(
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
            } else {
                if ($resolvedStudent === null) {
                    throw ValidationException::withMessages(['student_id' => ['Для заметки о поведении нужен ученик.']]);
                }
                \AiCore\Infrastructure\Composition\OwnerAdmission::resolve($this->behaviorNotes, \AiCore\Contracts\DictatedBehaviorNotePort::class)->insert(
                    schoolId: (string) $task->school_id,
                    studentId: $resolvedStudent,
                    authorId: $actorId,
                    kind: $resolvedKind ?? 'observation',
                    text: $body,
                    aiTaskId: $taskId,
                );
            }

            \AiCore\Infrastructure\Composition\OwnerAdmission::resolve($this->complete, \AiCore\Application\Run\CompleteAgentRun::class)->execute(taskId: $taskId, actorId: $actorId);
        });
    }

    public function reject(string $taskId, string $actorId, string $reason): void
    {
        \AiCore\Infrastructure\Composition\OwnerAdmission::resolve($this->confirmation, \AiCore\Contracts\TaskConfirmation::class)->reject(taskId: $taskId, actorId: $actorId, reason: $reason);
    }
}
