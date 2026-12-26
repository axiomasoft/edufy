<?php

declare(strict_types=1);

namespace Government\Domain\Enums;

/** Documentary reviewer admission slot state. */
enum ReviewerAdmissionState: string
{
    case Absent = 'absent';
    case Prepared = 'prepared';
    case InProgress = 'in_progress';
    case Consumed = 'consumed';
    case Expired = 'expired';
}
