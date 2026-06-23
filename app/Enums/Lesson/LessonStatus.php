<?php

declare(strict_types=1);

namespace App\Enums\Lesson;

/**
 * Жизненный цикл урока: scheduled → active → completed/missed/cancelled; active → interrupted
 * при технической ошибке.
 */
enum LessonStatus: string
{
    case Scheduled = 'scheduled';
    case Active = 'active';
    case Completed = 'completed';
    case Missed = 'missed';
    case Cancelled = 'cancelled';
    case Interrupted = 'interrupted';

    /**
     * Единый граф допустимых переходов урока — единственный источник истины:
     * scheduled → active/missed/cancelled; active → completed/interrupted/cancelled.
     * Из терминальных статусов (completed/missed/cancelled/interrupted) переходов нет,
     * поэтому повторная отмена/завершение уже закрытого урока отсекается на canTransitionTo().
     *
     * @return array<string, list<self>>
     */
    private static function transitionGraph(): array
    {
        return [
            self::Scheduled->value => [self::Active, self::Missed, self::Cancelled],
            self::Active->value => [self::Completed, self::Interrupted, self::Cancelled],
        ];
    }

    /** @return list<self> */
    public function allowedTransitions(): array
    {
        return self::transitionGraph()[$this->value] ?? [];
    }

    public function canTransitionTo(self $target): bool
    {
        return in_array(needle: $target, haystack: $this->allowedTransitions(), strict: true);
    }
}
