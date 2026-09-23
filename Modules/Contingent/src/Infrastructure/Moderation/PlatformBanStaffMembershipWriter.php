<?php

declare(strict_types=1);

namespace Contingent\Infrastructure\Moderation;

use Contingent\Contracts\PlatformBanStaffMembership;
use Contingent\Domain\Models\SchoolStaff;
use Illuminate\Support\Facades\DB;

final readonly class PlatformBanStaffMembershipWriter implements PlatformBanStaffMembership
{
    public function deactivateAllForUser(string $userId): void
    {
        $now = now();
        DB::table('idt_school_staff')
            ->where('user_id', $userId)
            ->where('is_active', true)
            ->update(['is_active' => false, 'fired_at' => $now, 'updated_at' => $now]);
    }

    public function deactivateForSchool(string $userId, string $schoolId): void
    {
        SchoolStaff::query()
            ->where('user_id', $userId)
            ->where('school_id', $schoolId)
            ->where('is_active', true)
            ->update(['is_active' => false, 'fired_at' => now()]);
    }

    public function restoreAllForUser(string $userId): void
    {
        SchoolStaff::query()->where('user_id', $userId)->update(['is_active' => true, 'fired_at' => null]);
    }

    public function restoreForSchool(string $userId, string $schoolId): void
    {
        SchoolStaff::query()
            ->where('user_id', $userId)
            ->where('school_id', $schoolId)
            ->update(['is_active' => true, 'fired_at' => null]);
    }
}
