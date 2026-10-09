<?php

declare(strict_types=1);

namespace Government\Infrastructure\Files;

use Files\Contracts\AttachableVisibility;
use Files\Contracts\FileData;
use Government\Domain\Fsm\Policies\MinistryVettingPolicy;
use Government\Domain\Models\MinistryStaffVerification;
use Government\Infrastructure\Composition\GovernmentAdmission;
use Edufy\Kernel\Tenancy\TenantContext;

final readonly class MinistryVerificationAttachable implements AttachableVisibility
{
    public function __construct(private MinistryVettingPolicy|\Closure|null $policy = null, private TenantContext|\Closure|null $tenant = null) {}

    public function canView(FileData $file, string $actorId): bool
    {
        GovernmentAdmission::require('government.files.verification_visibility');
        $v = $this->verification($file);

        return $v !== null && ($v->user_id === $actorId || $v->submitted_by === $actorId
            || GovernmentAdmission::resolve($this->policy, MinistryVettingPolicy::class)->reviewer(actorId: $actorId, subject: $v->attributesToArray()));
    }

    public function canPublish(FileData $file, string $actorId): bool
    {
        return false;
    }

    public function canAttach(FileData $file, string $actorId): bool
    {
        GovernmentAdmission::require('government.files.verification_visibility');
        $v = $this->verification($file);

        return $v !== null && ! in_array($v->status, ['approved', 'rejected', 'withdrawn'], true)
            && ($v->user_id === $actorId || $v->submitted_by === $actorId);
    }

    private function verification(FileData $file): ?MinistryStaffVerification
    {
        if (! GovernmentAdmission::resolve($this->tenant, TenantContext::class)->isPlatform() || $file->schoolId !== null || $file->attachableId === null) {
            return null;
        }

        return MinistryStaffVerification::query()->find($file->attachableId);
    }
}
