<?php

declare(strict_types=1);

namespace App\Actions\SessionTask;

use App\Enums\Lesson\TaskSource;
use App\Enums\Lesson\TaskStatus;
use App\Models\AI\Session;
use App\Models\Lesson\SessionTask;

/**
 * Создаёт ad-hoc-задачу внутри ИИ-сессии из текста условия.
 * Привязка к сессии берётся из маршрута, поэтому клиент её не передаёт; assignment_id здесь
 * всегда null — это ручной ввод, а не задача из домашки.
 */
final readonly class CreateSessionTaskAction
{
    public function execute(Session $session, string $taskText, TaskSource $taskSource): SessionTask
    {
        return $session->tasks()->create([
            'assignment_id' => null,
            'task_text' => $taskText,
            'task_source' => $taskSource,
            'status' => TaskStatus::InProgress,
        ]);
    }
}
