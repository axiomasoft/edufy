<?php

declare(strict_types=1);

namespace App\Enums\Lesson;

/**
 * Что породило событие телеметрии: периодический автозамер, голосовой маркер,
 * пауза в письме или запрос родителя.
 */
enum LessonEventTrigger: string
{
    case Auto = 'auto';
    case Speech = 'speech';
    case Pause = 'pause';
    case Parent = 'parent';
}
