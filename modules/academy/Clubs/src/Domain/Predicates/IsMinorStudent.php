<?php

declare(strict_types=1);

namespace Clubs\Domain\Predicates;

use Clubs\Application\Ports\Identity\StudentAgeReader;
use Clubs\Infrastructure\Composition\AcademyAdmission;
use Edufy\Runtime\CapabilityUnavailable;
use Throwable;

final readonly class IsMinorStudent
{
    public function __construct(private StudentAgeReader|\Closure|null $ages = null) {}

    public function __invoke(string $studentId): bool
    {
        AcademyAdmission::require('academy.membership.parent_relationship');
        try {
            return AcademyAdmission::resolve($this->ages, StudentAgeReader::class)->isMinor($studentId) !== false;
        } catch (CapabilityUnavailable $exception) {
            throw $exception;
        } catch (Throwable) {
            return true;
        }
    }
}
