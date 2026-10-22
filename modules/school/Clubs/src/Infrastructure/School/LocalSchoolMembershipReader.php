<?php

declare(strict_types=1);

namespace Clubs\Infrastructure\School;

use Clubs\Application\Ports\Identity\SchoolMembershipData;
use Clubs\Application\Ports\Identity\SchoolMembershipReader;
use Contingent\Contracts\SchoolMembershipReader as OwnerReader;

final readonly class LocalSchoolMembershipReader implements SchoolMembershipReader
{
    public function __construct(private OwnerReader $reader) {}

    public function schoolIds(string $userId): array
    {
        return $this->reader->schoolIds(userId: $userId);
    }

    public function inSchool(string $userId, string $schoolId): SchoolMembershipData
    {
        $data = $this->reader->inSchool(userId: $userId, schoolId: $schoolId);

        return new SchoolMembershipData(
            student: $data->student, parent: $data->parent, positions: $data->positions, homeroomClassIds: $data->homeroomClassIds,
        );
    }

    public function activeStaffUserIds(): array
    {
        return $this->reader->activeStaffUserIds();
    }

    public function adminDirectorStaffUserIds(): array
    {
        return $this->reader->adminDirectorStaffUserIds();
    }
}
