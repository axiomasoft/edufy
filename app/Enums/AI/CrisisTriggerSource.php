<?php

declare(strict_types=1);

namespace App\Enums\AI;

/**
 * Канал, в котором сработала детекция кризиса: речь, текст или анализ изображения.
 */
enum CrisisTriggerSource: string
{
    case Speech = 'speech';
    case Text = 'text';
    case Vlm = 'vlm';
}
