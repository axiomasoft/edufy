<?php

declare(strict_types=1);

namespace Clubs\Application\Ports\School;

/** Local consumer copy of Journal/Contracts/StudentLessonReadState (owner: school); owning School protocol pending. */
enum StudentLessonReadState: string
{
    case Complete = 'complete';
    case Unavailable = 'unavailable';
    case NotApplicable = 'not_applicable';
}
