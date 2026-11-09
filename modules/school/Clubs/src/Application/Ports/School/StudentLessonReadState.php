<?php

declare(strict_types=1);

namespace Clubs\Application\Ports\School;

/** Local consumer copy of Journal/Contracts/StudentLessonReadState (owner: school); delegated locally inside cell school. */
enum StudentLessonReadState: string
{
    case Complete = 'complete';
    case Unavailable = 'unavailable';
    case NotApplicable = 'not_applicable';
}
