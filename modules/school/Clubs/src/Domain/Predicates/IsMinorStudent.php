<?php

declare(strict_types=1);

namespace Clubs\Domain\Predicates;

use Clubs\Application\Ports\Identity\StudentAgeReader;
use Clubs\Infrastructure\Composition\SchoolAdmission;
use Edufy\Runtime\CapabilityUnavailable;
use Throwable;

final readonly class IsMinorStudent
{
    public function __construct(private StudentAgeReader|\Closure|null $ages = null) {}

    public function __invoke(string $studentId): bool
    {
        SchoolAdmission::require('school.membership.parent_relationship');
        try {
            return SchoolAdmission::resolve($this->ages, StudentAgeReader::class)->isMinor($studentId) !== false;
        } catch (CapabilityUnavailable $exception) {
            throw $exception;
        } catch (Throwable) {
            return true;
        }
    }
}
