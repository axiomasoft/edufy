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
}
