<?php

declare(strict_types=1);

namespace Journal\Domain\Enums;

enum SubmissionStatus: string
{
    case Assigned = 'assigned';
    case Submitted = 'submitted';
    case AiChecked = 'ai_checked';
    case TeacherReviewed = 'teacher_reviewed';
    case Returned = 'returned';
    case Late = 'late';
}
