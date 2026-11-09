<?php

declare(strict_types=1);

namespace Clubs\Infrastructure\School;

use Clubs\Application\Ports\School\ApprovedStaffVerificationData;
use Clubs\Application\Ports\School\ApprovedStaffVerificationReader;
use Contingent\Contracts\ApprovedStaffVerificationReader as OwnerReader;

final readonly class LocalApprovedStaffVerificationReader implements ApprovedStaffVerificationReader
{
    public function __construct(private OwnerReader $reader) {}

    public function forUserInSchool(string $userId, string $schoolId): ?ApprovedStaffVerificationData
    {
        $data = $this->reader->forUserInSchool(userId: $userId, schoolId: $schoolId);

        return $data === null ? null : new ApprovedStaffVerificationData(
            verificationId: $data->verificationId, userId: $data->userId, schoolId: $data->schoolId,
        );
    }
}
