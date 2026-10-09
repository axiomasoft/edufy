<?php

declare(strict_types=1);

namespace Journal\Domain\Enums;

enum GiaEntranceTestKind: string
{
    case FinalInterview = 'final_interview';
    case FinalEssay = 'final_essay';
}
