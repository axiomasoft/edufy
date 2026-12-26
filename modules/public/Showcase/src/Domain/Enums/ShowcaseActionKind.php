<?php

declare(strict_types=1);

namespace Showcase\Domain\Enums;

/** Moderation/review action requested from public showcase workflows. */
enum ShowcaseActionKind: string
{
    case TakeInReview = 'take_in_review';
    case SupplementChildGrade = 'supplement_child_grade';
    case Reject = 'reject';
}
