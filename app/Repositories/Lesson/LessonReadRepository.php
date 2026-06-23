<?php

declare(strict_types=1);

namespace App\Repositories\Lesson;

use App\Models\Lesson\Lesson;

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
}
