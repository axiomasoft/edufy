<?php

declare(strict_types=1);

namespace App\Enums\Lesson;

/**
 * Что инициировало снимок тетради/доски: пауза в письме, голосовой маркер, таймаут
 * или запрос родителя.
 */
enum ScreenshotTrigger: string
{
    case WritingPause = 'writing_pause';
    case SpeechMarker = 'speech_marker';
    case Timeout = 'timeout';
    case ParentRequest = 'parent_request';
}
