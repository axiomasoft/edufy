<?php

declare(strict_types=1);

namespace Journal\Contracts;

final readonly class AttendanceInput
{
    public function __construct(public string $studentId, public string $status, public ?int $minutesLate = null, public ?string $excuseType = null, public ?string $comment = null) {}
}
