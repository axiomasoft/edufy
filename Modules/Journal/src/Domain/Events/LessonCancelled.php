<?php

declare(strict_types=1);

namespace Journal\Domain\Events;

use Edufy\Kernel\Events\DomainEvent;

final class LessonCancelled extends DomainEvent
{
    public static function name(): string
    {
        return 'journal.lesson.cancelled';
    }
}
