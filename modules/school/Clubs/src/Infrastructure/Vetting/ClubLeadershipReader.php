<?php

declare(strict_types=1);

namespace Clubs\Infrastructure\Vetting;

use Clubs\Contracts\ClubLeadership;
use Clubs\Domain\Models\ClubStaff;
use Clubs\Domain\Models\ClubStaffVerification;
use Illuminate\Support\Facades\DB;

final readonly class ClubLeadershipReader implements ClubLeadership
{
    public function canLead(string $userId, string $clubId): bool
    {
        return DB::transaction(function () use ($userId, $clubId): bool {
            // Keep each table's school/platform scope independent and the active staff pointers stable until the verdict read.
            $pointers = ClubStaff::query()->where('user_id', $userId)->where('club_id', $clubId)->where('is_active', true)
                ->whereNotNull('verification_id')->orderBy('id')->sharedLock()->pluck('verification_id', 'id');
            if ($pointers->isEmpty()) {
                return false;
            }
            $approved = ClubStaffVerification::query()->where('status', 'approved')->whereIn('id', $pointers->values())
                ->pluck('club_staff_id', 'id');

            return $pointers->contains(fn (string $verification, string $staff): bool => $approved->get($verification) === $staff);
        });
    }
}
