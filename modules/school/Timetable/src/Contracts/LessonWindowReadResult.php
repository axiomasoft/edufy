<?php

declare(strict_types=1);

namespace Timetable\Contracts;

final readonly class LessonWindowReadResult
{
    /** @param list<LessonWindowData> $lessons */
    public function __construct(public bool $complete, public array $lessons, public ?string $reason = null) {}
}
