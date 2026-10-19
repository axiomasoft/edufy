<?php

declare(strict_types=1);

namespace Journal\Domain\Enums;

enum MarkSource: string
{
    case Manual = 'manual';
    case AiConfirmed = 'ai_confirmed';
}
