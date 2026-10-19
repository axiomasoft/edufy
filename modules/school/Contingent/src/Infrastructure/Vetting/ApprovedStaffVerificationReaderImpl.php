<?php

declare(strict_types=1);

namespace Contingent\Infrastructure\Vetting;

use Contingent\Contracts\ApprovedStaffVerificationData;
use Contingent\Contracts\ApprovedStaffVerificationReader;
use Contingent\Domain\Models\SchoolStaff;
use Contingent\Domain\Models\StaffVerification;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Support\Facades\DB;
use LogicException;

final readonly class ApprovedStaffVerificationReaderImpl implements ApprovedStaffVerificationReader
{
    public function __construct(private TenantContext $tenant) {}

    public function forUserInSchool(string $userId, string $schoolId): ?ApprovedStaffVerificationData
    {
        TenantKey::assertColumn($this->tenant, $schoolId);
        if (DB::connection()->transactionLevel() === 0) {
            throw new LogicException('Переиспользование источника требует транзакцию создания.');
        }
        $source = StaffVerification::query()->where('school_id', $schoolId)->where('status', 'approved')
            ->whereHas('schoolStaff', fn ($query) => $query->where('user_id', $userId)->where('is_active', true))
            ->orderBy('id')->lockForUpdate()->first();

        if ($source === null) {
            return null;
        }
        $staffId = $source->getAttribute('school_staff_id');
        if (! is_string($staffId)) {
            throw new LogicException('Источник не содержит UUID кадровой строки.');
        }
        $staff = SchoolStaff::query()->whereKey($staffId)->where('school_id', $schoolId)
            ->where('user_id', $userId)->where('is_active', true)->lockForUpdate()->first();

        return $staff === null ? null : new ApprovedStaffVerificationData(verificationId: $source->id, userId: $userId, schoolId: $schoolId);
    }
}
