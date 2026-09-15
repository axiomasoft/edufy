<?php

declare(strict_types=1);

namespace Clubs\Infrastructure\Files;

use Clubs\Domain\Fsm\Policies\ClubVettingPolicy;
use Clubs\Domain\Models\ClubStaffVerification;
use Files\Contracts\AttachableVisibility;
use Illuminate\Database\Eloquent\Model;

final readonly class ClubVerificationAttachable implements AttachableVisibility
{
    public function __construct(private ClubVettingPolicy $policy) {}

    // Legacy Files visibility contract supplies a file; keep the foreign Model out of Clubs imports.
    public function canView(mixed $file, string $actorId): bool
    {
        $verification = $this->verificationFor($file);
        if ($verification === null) {
            return false;
        }
        $subject = $verification->attributesToArray();

        return $this->policy->applicant(actorId: $actorId, subject: $subject)
            || $this->policy->reviewer(actorId: $actorId, subject: $subject);
    }

    public function canPublish(mixed $file, string $actorId): bool
    {
        return false;
    }

    /** Replacement requires the candidate's own upload; reviewer visibility grants no upload reuse. */
    public function canAttach(mixed $file, string $actorId): bool
    {
        $verification = $this->verificationFor($file);

        return $verification !== null
            && $this->policy->applicant(actorId: $actorId, subject: $verification->attributesToArray());
    }

    private function verificationFor(mixed $file): ?ClubStaffVerification
    {
        if (! $file instanceof Model) {
            return null;
        }
        $id = $file->getAttribute('attachable_id');
        if (! is_string($id)) {
            return null;
        }
        $verification = ClubStaffVerification::query()->whereKey($id)->first();

        return $verification !== null && $file->getAttribute('school_id') === $verification->school_id ? $verification : null;
    }
}
