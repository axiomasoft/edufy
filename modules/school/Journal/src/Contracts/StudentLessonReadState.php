<?php

declare(strict_types=1);

namespace Journal\Contracts;

enum StudentLessonReadState: string
{
    case Complete = 'complete';
    case Unavailable = 'unavailable';
    case NotApplicable = 'not_applicable';
}
