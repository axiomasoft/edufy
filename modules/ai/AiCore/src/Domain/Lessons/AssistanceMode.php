<?php

declare(strict_types=1);

namespace AiCore\Domain\Lessons;

/** Pedagogical intent only; a mode never grants an owner permission or an execution capability. */
enum AssistanceMode: string
{
    case Explain = 'explain';
    case Guide = 'guide';
    case Check = 'check';
    case Practice = 'practice';

    public function directive(): string
    {
        return match ($this) {
            self::Explain => 'Объясни понятие по разрешённому материалу и задай один вопрос для проверки понимания.',
            self::Guide => 'Продолжи рассуждение ученика одним наводящим вопросом без готового решения.',
            self::Check => 'Проверь ход рассуждения ученика, укажи место ошибки и задай один уточняющий вопрос.',
            self::Practice => 'Предложи одно упражнение по разрешённому материалу без ответа; дождись попытки ученика.',
        };
    }
}
