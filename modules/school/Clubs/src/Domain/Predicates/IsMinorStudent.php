<?php

declare(strict_types=1);

namespace Clubs\Domain\Predicates;

use Clubs\Application\Ports\Identity\StudentAgeReader;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Runtime\Composition\RuntimeOwnerAdmission;
use Throwable;

final readonly class IsMinorStudent
{
    public function __construct(private StudentAgeReader|\Closure|null $ages = null) {}

    public function __invoke(string $studentId): bool
    {
        RuntimeOwnerAdmission::requireFor('school.membership.parent_relationship', 'school');
        try {
            return RuntimeOwnerAdmission::resolveCollaborator($this->ages, StudentAgeReader::class)->isMinor($studentId) !== false;
        } catch (CapabilityUnavailable $exception) {
            throw $exception;
        } catch (Throwable) {
            return true;
        }
    }
}
