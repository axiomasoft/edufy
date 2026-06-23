<?php

declare(strict_types=1);

namespace App\Actions\SessionTask;

use App\Enums\Lesson\TaskStatus;
use App\Models\Lesson\SessionTask;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Применяет правку задачи: текст условия и/или смену статуса по графу TaskStatus.
 * Нелегальный переход (например solved -> in_progress) роняем ValidationException,
 * чтобы клиент получил 422 VALIDATION_FAILED — то же тело ошибки, что и у формы.
 *
 * @phpstan-type TaskUpdateAttributes array{
 *     task_text?: string,
 *     status?: TaskStatus,
 *     attempts?: int,
 *     hints_used?: int,
 * }
 */
final readonly class UpdateSessionTaskAction
{
    /**
     * @param  TaskUpdateAttributes  $attributes
     */
    public function execute(SessionTask $task, array $attributes): SessionTask
    {
        $newStatus = $attributes['status'] ?? null;

        if ($newStatus instanceof TaskStatus && ! $task->status->canTransitionTo($newStatus)) {
            throw ValidationException::withMessages([
                'status' => "Недопустимый переход статуса: {$task->status->value} -> {$newStatus->value}.",
            ]);
        }

        return DB::transaction(function () use ($task, $attributes, $newStatus): SessionTask {
            $task->fill(array_intersect_key($attributes, array_flip([
                'task_text', 'attempts', 'hints_used',
            ])));

            // Переход в терминальный статус фиксируем временем завершения — оно питает
            // метрику сессии и отчёт по решённым задачам.
            if ($newStatus instanceof TaskStatus && $newStatus !== $task->status) {
                $task->status = $newStatus;

                if ($newStatus === TaskStatus::Solved) {
                    $task->completed_at = now();
                }
            }

            $task->save();

            return $task->refresh();
        });
    }
}
