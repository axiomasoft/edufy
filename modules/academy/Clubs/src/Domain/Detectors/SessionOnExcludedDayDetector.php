<?php

declare(strict_types=1);

namespace Clubs\Domain\Detectors;

use Clubs\Application\Ports\Platform\SettingsPort;
use Clubs\Infrastructure\Composition\AcademyAdmission;
use Edufy\Kernel\Support\ModelSnapshot;
use Edufy\Kernel\Tenancy\TenantContext;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;

final readonly class SessionOnExcludedDayDetector
{
    public function __construct(
        private SettingsPort|\Closure|null $settings = null,
        private TenantContext|\Closure|null $tenant = null,
    ) {}

    /** @return list<string> */
    public function sessionIds(): array
    {
        AcademyAdmission::require('academy.detectors.school_calendar');
        $ids = [];
        $enabledBySchool = [];
        foreach (DB::table('org_club_sessions as session')
            ->join('org_clubs as club', 'club.id', '=', 'session.club_id')
            ->join('org_calendar_days as calendar_day', function (JoinClause $join): void {
                $join->on('calendar_day.school_id', '=', 'session.school_id')
                    ->on('calendar_day.date', '=', 'session.date')
                    ->whereNull('calendar_day.grade')
                    ->whereNull('calendar_day.class_id')
                    ->whereIn('calendar_day.day_type', ['holiday', 'vacation']);
            })
            ->whereNotNull('session.school_id')
            ->orderBy('session.id')
            ->get(['session.id', 'session.school_id']) as $row) {
            if (! is_string($row->id) || ! is_string($row->school_id)) {
                continue;
            }
            if (! array_key_exists($row->school_id, $enabledBySchool)) {
                $enabledBySchool[$row->school_id] = AcademyAdmission::resolve($this->tenant, TenantContext::class)->runForSchool(
                    schoolId: $row->school_id,
                    operation: fn (): mixed => AcademyAdmission::resolve($this->settings, SettingsPort::class)->resolve(key: 'clubs.follow_school_calendar', scopeIds: ['school' => $row->school_id]),
                ) === true;
            }
            if ($enabledBySchool[$row->school_id]) {
                $ids[] = $row->id;
            }
        }

        return ModelSnapshot::stringList($ids);
    }
}
