<?php

declare(strict_types=1);

namespace Identity\Infrastructure;

use Carbon\CarbonImmutable;
use DateTimeImmutable;
use DateTimeInterface;
use Identity\Contracts\AgeBand;
use Identity\Contracts\StudentAgeReader as Reader;
use Identity\Domain\Models\User;

final readonly class StudentAgeReader implements Reader
{
    public function isMinor(string $studentId): ?bool
    {
        return match ($this->ageBand(userId: $studentId)) {
            AgeBand::Unknown => null,
            AgeBand::Adult => false,
            AgeBand::Child, AgeBand::Teen => true,
        };
    }

    public function ageBand(string $userId): AgeBand
    {
        $ageYears = $this->ageYears(userId: $userId);

        if ($ageYears === null) {
            return AgeBand::Unknown;
        }

        if ($ageYears < 13) {
            return AgeBand::Child;
        }

        if ($ageYears < 18) {
            return AgeBand::Teen;
        }

        return AgeBand::Adult;
    }

    public function ageYears(string $userId): ?int
    {
        $birthDate = User::query()->whereKey($userId)->value('birth_date');

        if (! is_string($birthDate) && ! $birthDate instanceof DateTimeInterface) {
            return null;
        }

        $born = $birthDate instanceof DateTimeInterface
            ? DateTimeImmutable::createFromInterface($birthDate)
            : new DateTimeImmutable($birthDate);

        $today = CarbonImmutable::today('UTC');

        return $born > $today ? null : $born->diff($today)->y;
    }
}
