<?php

declare(strict_types=1);

namespace Clubs\Infrastructure\Detectors;

use Clubs\Application\Ports\Platform\SettingsPort;
use Clubs\Application\Ports\School\ScheduleSource;
use Clubs\Infrastructure\Composition\AcademyAdmission;
use Edufy\Kernel\Support\ModelSnapshot;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Support\Facades\DB;

/**
 * C3.1: school club sessions on a whole-school holiday or vacation. Calendar days are school-owned facts read through
 * school.schedule_source.calendar in each school's own scope (no foreign SQL); schools that do not follow the school
 * calendar are skipped. An unavailable school fails the run (CapabilityUnavailable), never reports "no rows".
 */
final readonly class SessionOnExcludedDayDetector
{
    private const array EXCLUDED = ['holiday', 'vacation'];

    public function __construct(
        private SettingsPort|\Closure|null $settings = null,
        private TenantContext|\Closure|null $tenant = null,
        private ScheduleSource|\Closure|null $schedule = null,
    ) {}

    /** @return list<string> */
    public function sessionIds(): array
    {
        AcademyAdmission::require('academy.detectors.school_calendar');
        $tenant = AcademyAdmission::resolve($this->tenant, TenantContext::class);
        $ids = [];
        $enabled = [];
        $excluded = [];
        foreach (DB::table('org_club_sessions')->whereNotNull('org_club_sessions.school_id')->orderBy('org_club_sessions.id')
            ->get(['org_club_sessions.id', 'org_club_sessions.school_id', 'org_club_sessions.date']) as $row) {
            if (! is_string($row->id) || ! is_string($row->school_id) || ! is_string($row->date)) {
                continue;
            }
            $school = $row->school_id;
            $date = substr($row->date, 0, 10);
            $enabled[$school] ??= $tenant->runFor(new TenantKey('school', $school), fn (): mixed => AcademyAdmission::resolve($this->settings, SettingsPort::class)
                ->resolve(key: 'clubs.follow_school_calendar', scopeIds: ['school' => $school])) === true;
            if (! $enabled[$school]) {
                continue;
            }
            $excluded[$school][$date] ??= $tenant->runFor(new TenantKey('school', $school), function () use ($date): bool {
                foreach (AcademyAdmission::resolve($this->schedule, ScheduleSource::class)->calendar($date) as $day) {
                    if ($day->grade === null && $day->classId === null && in_array($day->type, self::EXCLUDED, true)) {
                        return true;
                    }
                }

                return false;
            });
            if ($excluded[$school][$date]) {
                $ids[] = $row->id;
            }
        }

        return ModelSnapshot::stringList($ids);
    }
}
