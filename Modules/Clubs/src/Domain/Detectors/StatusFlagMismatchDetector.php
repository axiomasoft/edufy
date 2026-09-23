<?php

declare(strict_types=1);

namespace Clubs\Domain\Detectors;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Platform\Domain\Models\ModelSnapshot;

final readonly class StatusFlagMismatchDetector
{
    /** @return list<string> */
    public function memberIds(): array
    {
        return ModelSnapshot::stringList(DB::table('org_club_members')
            ->where(function (Builder $query): void {
                $query->whereIn('status', ['left', 'rejected', 'removed'])
                    ->whereNull('left_at');
            })
            ->orWhere(function (Builder $query): void {
                $query->whereIn('status', ['pending', 'active'])
                    ->whereNotNull('left_at');
            })
            ->orderBy('id')->pluck('id')->all());
    }

    /** @return list<string> */
    public function staffIds(): array
    {
        return ModelSnapshot::stringList(DB::table('org_club_staff')
            ->where('is_active', true)
            ->whereNotNull('ended_at')
            ->orderBy('id')->pluck('id')->all());
    }
}
