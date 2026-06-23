<?php

declare(strict_types=1);

namespace App\Services\Education;

use App\Exceptions\Session\DisciplineNotResolvedException;
use App\Models\Education\Discipline;

/**
 * Резолвер дисциплины по предмету запроса.
 *
 * lsn_lessons.discipline_id и ai_sessions.discipline_id — NOT NULL с FK на edu_disciplines,
 * поэтому при старте сессии нельзя оставить дисциплину пустой (как ошибочно предполагали
 * build-notes). subject ('mathematics') маппится в code дисциплины через config, а уже по code
 * берётся реальная строка справочника. Нет маппинга или нет дисциплины → 422: это брешь в
 * seed-данных/конфиге, а не вина пользователя.
 */
final readonly class SubjectDisciplineResolver
{
    public function resolveId(string $subject): string
    {
        /** @var array<string, string> $map */
        $map = config('edufy.session.subject_disciplines', []);

        $code = $map[$subject] ?? null;

        if ($code === null) {
            throw new DisciplineNotResolvedException;
        }

        $disciplineId = Discipline::query()
            ->where('code', $code)
            ->value('id');

        if ($disciplineId === null) {
            throw new DisciplineNotResolvedException;
        }

        return (string) $disciplineId;
    }
}
