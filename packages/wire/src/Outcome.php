<?php

declare(strict_types=1);

namespace Edufy\Wire;

/** Whether the owner effect happened: unknown means "reconcile via status with the same operation_id", never "retry with a new id". */
enum Outcome: string
{
    case NotApplied = 'not_applied';
    case Applied = 'applied';
    case Unknown = 'unknown';
}
