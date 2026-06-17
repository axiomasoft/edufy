<?php

declare(strict_types=1);

namespace App\Enums\Lesson;

/**
 * Причина пропуска урока.
 */
enum MissedReason: string
{
    case StudentAbsent = 'student_absent';
    case TechnicalIssue = 'technical_issue';
    case CancelledByParent = 'cancelled_by_parent';
    case Other = 'other';
}
