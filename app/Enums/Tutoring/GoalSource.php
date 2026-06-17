<?php

declare(strict_types=1);

namespace App\Enums\Tutoring;

/**
 * Кто поставил учебную цель: родитель, учитель, админ или сам ИИ (по карте знаний).
 */
enum GoalSource: string
{
    case Parent = 'parent';
    case Teacher = 'teacher';
    case Admin = 'admin';
    case AiDetected = 'ai_detected';
}
