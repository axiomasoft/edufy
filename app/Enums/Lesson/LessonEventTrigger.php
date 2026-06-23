<?php

declare(strict_types=1);

namespace App\Enums\Lesson;

/**
 * Что породило событие телеметрии: периодический автозамер, голосовой маркер,
 * пауза в письме, запрос родителя или фоновый процесс системы (scheduler).
 */
enum LessonEventTrigger: string
{
    case Auto = 'auto';
    case Speech = 'speech';
    case Pause = 'pause';
    case Parent = 'parent';
    case System = 'system';
}
