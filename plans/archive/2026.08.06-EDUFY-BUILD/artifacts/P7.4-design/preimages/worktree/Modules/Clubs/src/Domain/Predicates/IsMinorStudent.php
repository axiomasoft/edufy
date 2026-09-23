<?php

declare(strict_types=1);

namespace Clubs\Domain\Predicates;

use Identity\Contracts\StudentAgeReader;
use Throwable;

final readonly class IsMinorStudent
{
    public function __construct(private StudentAgeReader $ages) {}

    public function __invoke(string $studentId): bool
    {
        try {
            return $this->ages->isMinor($studentId) !== false;
        } catch (Throwable) {
            return true;
        }
    }
}
