<?php

declare(strict_types=1);

namespace Identity\Infrastructure;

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
        $birthDate = User::query()->whereKey($userId)->value('birth_date');

        if (! is_string($birthDate) && ! $birthDate instanceof DateTimeInterface) {
            return AgeBand::Unknown;
        }

        $born = $birthDate instanceof DateTimeInterface
            ? DateTimeImmutable::createFromInterface($birthDate)
            : new DateTimeImmutable($birthDate);

        $age = $born->diff(new DateTimeImmutable('today'))->y;

        if ($age < 13) {
            return AgeBand::Child;
        }

        if ($age < 18) {
            return AgeBand::Teen;
        }

        return AgeBand::Adult;
    }
}
