<?php

declare(strict_types=1);

namespace Contingent\Infrastructure\Files;

use Contingent\Application\Ports\Files\AttachableVisibility;
use Contingent\Application\Ports\Files\FileData;
use Contingent\Domain\Fsm\Policies\VettingPolicy;
use Contingent\Domain\Models\StaffVerification;

final readonly class StaffVerificationAttachable implements AttachableVisibility
{
    public function __construct(private VettingPolicy $policy) {}

    public function canView(FileData $file, string $actorId): bool
    {
        $verification = $this->verificationFor($file);
        if ($verification === null) {
            return false;
        }
        $subject = $verification->attributesToArray();

        return $this->policy->applicant(actorId: $actorId, payload: $subject)
            || $this->policy->reviewer(actorId: $actorId, subject: $subject);
    }

    public function canPublish(FileData $file, string $actorId): bool
    {
        return false;
    }

    /** Replacement requires the applicant's own upload; reviewer visibility grants no upload reuse. */
    public function canAttach(FileData $file, string $actorId): bool
    {
        $verification = $this->verificationFor($file);

        return $verification !== null
            && $this->policy->applicant(actorId: $actorId, payload: $verification->attributesToArray());
    }

    private function verificationFor(FileData $file): ?StaffVerification
    {
        $id = $file->attachableId;
        if ($id === null) {
            return null;
        }
        $verification = StaffVerification::query()->whereKey($id)->first();

        return $verification !== null && $file->schoolId === $verification->school_id ? $verification : null;
    }
}
