<?php

declare(strict_types=1);

namespace App\Enums\Lesson;

/**
 * Статус решения задачи в сессии.
 *
 * Граф переходов одношаговый: из работы (in_progress) задача уходит в один из трёх
 * исходов и там фиксируется. Терминальные статусы назад не возвращаются — иначе
 * метрики сессии (tasks_completed, completed_at) теряют смысл.
 */
enum TaskStatus: string
{
    case InProgress = 'in_progress';
    case Solved = 'solved';
    case Abandoned = 'abandoned';
    case NeedsReview = 'needs_review';

    /**
     * Куда статус может перейти. Пустой массив — терминальный статус.
     *
     * @return array<int, self>
     */
    public function allowedTransitions(): array
    {
        return match ($this) {
            self::InProgress => [self::Solved, self::Abandoned, self::NeedsReview],
            self::Solved, self::Abandoned, self::NeedsReview => [],
        };
    }

    /**
     * Разрешён ли переход в целевой статус. Переход в тот же статус считаем допустимым
     * no-op, чтобы идемпотентный PATCH с неизменным status не падал валидацией.
     */
    public function canTransitionTo(self $target): bool
    {
        return $target === $this || in_array(needle: $target, haystack: $this->allowedTransitions(), strict: true);
    }
}
