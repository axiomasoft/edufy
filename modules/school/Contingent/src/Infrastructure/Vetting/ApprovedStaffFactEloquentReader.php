<?php

declare(strict_types=1);

namespace Contingent\Infrastructure\Vetting;

use Carbon\CarbonImmutable;
use Contingent\Contracts\ApprovedStaffFact;
use Contingent\Contracts\ApprovedStaffFactReader;
use Contingent\Domain\Models\SchoolStaff;
use Contingent\Domain\Models\StaffVerification;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use LogicException;

/** Same approved + active school/user predicate as ApprovedStaffVerificationReaderImpl, without its mutation transaction and locks. */
final readonly class ApprovedStaffFactEloquentReader implements ApprovedStaffFactReader
{
    public function __construct(private TenantContext $tenant) {}

    public function approvedActiveStaff(string $userId, string $schoolId): ?ApprovedStaffFact
    {
        TenantKey::assertColumn($this->tenant, $schoolId);
        $source = StaffVerification::query()->where('school_id', $schoolId)->where('status', 'approved')
            ->whereHas('schoolStaff', fn ($query) => $query->where('user_id', $userId)->where('is_active', true))
            ->orderBy('id')->first();
        if ($source === null) {
            return null;
        }
        $staffId = $source->getAttribute('school_staff_id');
        if (! is_string($staffId)) {
            throw new LogicException('Источник не содержит UUID кадровой строки.');
        }
        $staff = SchoolStaff::query()->whereKey($staffId)->where('school_id', $schoolId)
            ->where('user_id', $userId)->where('is_active', true)->first();
        if ($staff === null) {
            return null;
        }
        $verified = CarbonImmutable::instance($source->updated_at);
        $hired = CarbonImmutable::instance($staff->updated_at);

        return new ApprovedStaffFact(verificationId: $source->id, userId: $userId, schoolId: $schoolId, updatedAt: $verified->greaterThan($hired) ? $verified : $hired);
    }
}
