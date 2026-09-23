<?php

declare(strict_types=1);

namespace AiCore\Domain\Sessions\Enums;

enum VlmTriggerType: string
{
    case Manual = 'manual';
    case Periodic = 'periodic';
    case PageFocus = 'page_focus';
    case HintRequest = 'hint_request';
}
