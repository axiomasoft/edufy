<?php

declare(strict_types=1);

namespace AiCore\Domain\Enums;

enum CrisisReviewVerdict: string
{
    case Confirmed = 'confirmed';
    case FalsePositive = 'false_positive';
    case Escalated = 'escalated';
    case Dismissed = 'dismissed';
}
