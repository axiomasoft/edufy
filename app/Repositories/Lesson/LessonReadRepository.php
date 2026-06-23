<?php

declare(strict_types=1);

namespace App\Repositories\Lesson;

use App\Models\Lesson\Lesson;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Collection;

/**
 * Read-side урока. Видимость (опекунство по lesson->student_id) решается в контроллере
 * GuardianGuard'ом ДО обращения сюда — репозиторий лишь достаёт строку. Несуществующий урок
 * → 404 через findOrFail (ModelNotFoundException рендерится стандартным хендлером).
 */
final readonly class LessonReadRepository
{
    public function findOrFail(string $lessonId): Lesson
    {
        return Lesson::query()->findOrFail($lessonId);
    }

    /**
     * Плановые уроки, чьё окно ожидания истекло (scheduled_at < $before) — кандидаты на
     * авто-перевод в missed. Фильтрация — в model scope (overdueScheduled), повторно
     * проверять статус не нужно: scope гарантирует только scheduled.
     *
     * @return Collection<int, Lesson>
     */
    public function overdueScheduled(CarbonInterface $before): Collection
    {
        return Lesson::query()
            ->overdueScheduled(before: $before)
            ->get();
    }
}
