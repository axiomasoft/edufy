<?php

declare(strict_types=1);

namespace Identity\Infrastructure;

use Identity\Contracts\StudentAgeReader as Reader;
use Identity\Domain\Models\User;

final readonly class StudentAgeReader implements Reader
{
    public function isMinor(string $studentId): ?bool
    {
        $birthDate = User::query()->whereKey($studentId)->value('birth_date');

        if ($birthDate === null) {
            return null;
        }

        return now()->startOfDay()->lt(now()->parse($birthDate)->addYears(18));
    }
}
