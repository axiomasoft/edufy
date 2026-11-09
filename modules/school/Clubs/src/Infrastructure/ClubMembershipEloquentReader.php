<?php

declare(strict_types=1);

namespace Clubs\Infrastructure;

use Clubs\Contracts\ClubMembershipReader;
use Clubs\Domain\Enums\ClubMemberStatus;
use Clubs\Domain\Models\Club;
use Clubs\Domain\Models\ClubMember;

final readonly class ClubMembershipEloquentReader implements ClubMembershipReader
{
    public function isActiveMember(string $studentId, string $clubId): bool
    {
        return ClubMember::query()
            ->where(column: 'student_id', operator: '=', value: $studentId)
            ->where(column: 'club_id', operator: '=', value: $clubId)
            ->where(column: 'status', operator: '=', value: ClubMemberStatus::Active)
            ->exists();
    }

    public function belongsToSchool(string $clubId, string $schoolId): bool
    {
        return Club::query()
            ->whereKey($clubId)
            ->where(column: 'school_id', operator: '=', value: $schoolId)
            ->exists();
    }
}
