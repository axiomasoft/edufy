<?php

declare(strict_types=1);

namespace App\Enums\Lesson;

/**
 * Источник конкретной задачи внутри сессии.
 */
enum TaskSource: string
{
    case Assignment = 'assignment';
    case StudentPhoto = 'student_photo';
    case StudentVoice = 'student_voice';
    case AiGenerated = 'ai_generated';
}
