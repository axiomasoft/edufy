<?php

declare(strict_types=1);

namespace AiCore\Domain\Enums;

enum SummaryVisibility: string
{
    case Draft = 'draft';
    case Published = 'published';
    case Suppressed = 'suppressed';
}
