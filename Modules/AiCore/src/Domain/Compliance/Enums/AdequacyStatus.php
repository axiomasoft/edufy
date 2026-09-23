<?php

declare(strict_types=1);

namespace AiCore\Domain\Compliance\Enums;

enum AdequacyStatus: string
{
    case Adequate = 'adequate';
    case NonAdequate = 'non_adequate';
    case Unknown = 'unknown';
}
