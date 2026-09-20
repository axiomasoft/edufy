<?php

declare(strict_types=1);

namespace Clubs\Infrastructure\Files;

use Clubs\Domain\Fsm\Policies\ClubVettingPolicy;
use Clubs\Domain\Models\ClubStaffVerification;
use Files\Contracts\AttachableVisibility;
use Files\Contracts\FileData;

final readonly class ClubVerificationAttachable implements AttachableVisibility
{
    public function __construct(private ClubVettingPolicy $policy) {}

    public function canView(FileData $file, string $actorId): bool
    {
        $verification = $this->verificationFor($file);
        if ($verification === null) {
            return false;
        }
        $subject = $verification->attributesToArray();

        return $this->policy->applicant(actorId: $actorId, subject: $subject)
            || $this->policy->reviewer(actorId: $actorId, subject: $subject);
    }

    public function canPublish(FileData $file, string $actorId): bool
    {
        return false;
    }

    /** Replacement requires the candidate's own upload; reviewer visibility grants no upload reuse. */
    public function canAttach(FileData $file, string $actorId): bool
    {
        $verification = $this->verificationFor($file);

        return $verification !== null
            && $this->policy->applicant(actorId: $actorId, subject: $verification->attributesToArray());
    }

    private function verificationFor(FileData $file): ?ClubStaffVerification
    {
        $id = $file->attachableId;
        if ($id === null) {
            return null;
        }
        $verification = ClubStaffVerification::query()->whereKey($id)->first();

        return $verification !== null && $file->schoolId === $verification->school_id ? $verification : null;
    }
}
