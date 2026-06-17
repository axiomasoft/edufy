<?php

declare(strict_types=1);

namespace App\Enums\AI;

/**
 * Что инициировало VLM-анализ тетради.
 */
enum VlmTriggerType: string
{
    case Timeout = 'timeout';
    case SpeechMarker = 'speech_marker';
    case Pause = 'pause';
    case ParentRequest = 'parent_request';
}
