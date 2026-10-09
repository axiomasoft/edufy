<?php

declare(strict_types=1);

namespace AiCore\Domain\Enums;

enum TchReportStatus: string
{
    case Draft = 'draft';
    case Final = 'final';
}
