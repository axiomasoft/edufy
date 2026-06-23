<?php

declare(strict_types=1);

namespace App\Enums\AI;

/**
 * Статус ИИ-сессии (подчинена уроку lsn_lessons).
 */
enum SessionStatus: string
{
    case Active = 'active';
    case Completed = 'completed';
    case Interrupted = 'interrupted';

    /**
     * Единый граф допустимых переходов статуса сессии — единственный источник истины.
     * active → completed (штатное завершение) и active → interrupted (техническая ошибка).
     * Из терминальных статусов переходов нет, поэтому повторный end уже завершённой сессии
     * отсекается на уровне canTransitionTo().
     *
     * @return array<string, list<self>>
     */
    private static function transitionGraph(): array
    {
        return [
            self::Active->value => [self::Completed, self::Interrupted],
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
