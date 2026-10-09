<?php

declare(strict_types=1);

namespace Clubs\Infrastructure\Vetting;

use Clubs\Contracts\ClubLeadership;
use Clubs\Domain\Models\ClubStaff;

final readonly class ClubLeadershipReader implements ClubLeadership
{
    public function canLead(string $userId, string $clubId): bool
    {
        return ClubStaff::query()->where('user_id', $userId)->where('club_id', $clubId)->where('is_active', true)
            ->whereHas('verification', fn ($query) => $query->where('status', 'approved')->whereColumn('club_staff_id', 'org_club_staff.id'))->exists();
    }
}
