<?php

declare(strict_types=1);

namespace App\Enums\AI;

/**
 * Стиль подсказки ИИ: мягкая, прямая или наводящий вопрос (зависит от методики).
 */
enum HintType: string
{
    case Gentle = 'gentle';
    case Direct = 'direct';
    case Question = 'question';
}
