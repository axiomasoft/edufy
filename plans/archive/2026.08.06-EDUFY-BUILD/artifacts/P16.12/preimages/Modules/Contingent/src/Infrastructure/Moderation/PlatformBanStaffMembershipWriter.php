<?php

declare(strict_types=1);

namespace Contingent\Infrastructure\Moderation;

use Contingent\Contracts\PlatformBanStaffMembership;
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
}
