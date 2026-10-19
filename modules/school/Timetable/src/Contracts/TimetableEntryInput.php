<?php

declare(strict_types=1);

namespace Timetable\Contracts;

final readonly class TimetableEntryInput
{
    /** @param array<string, mixed> $attributes */
    public function __construct(public array $attributes) {}
}
