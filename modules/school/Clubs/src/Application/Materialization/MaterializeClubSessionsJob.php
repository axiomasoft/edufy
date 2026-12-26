<?php

declare(strict_types=1);

namespace Clubs\Application\Materialization;

use Clubs\Application\Overlap\LessonOverlapCheck;
use Clubs\Application\Ports\Platform\SettingsPort;
use Clubs\Application\Ports\School\SchoolReader;
use Clubs\Domain\Events\ClubSessionsMaterialized;
use Clubs\Domain\Models\Club;
use Clubs\Domain\Models\ClubMember;
use Clubs\Domain\Models\ClubSchedule;
use DateInterval;
use DateTimeImmutable;
use DateTimeZone;
use Edufy\Kernel\Audit\AuditPort;
use Edufy\Kernel\Audit\AuditRecord;
use Edufy\Kernel\Events\EventBus;
use Edufy\Kernel\Events\EventRegistry;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\Composition\RuntimeOwnerAdmission;
use Illuminate\Support\Facades\DB;
use LogicException;

final readonly class MaterializeClubSessionsJob
{
    public function __construct(
        private TenantContext|\Closure|null $tenant = null,
        private SettingsPort|\Closure|null $settings = null,
        private SchoolReader|\Closure|null $schools = null,
        private CalendarFilter|\Closure|null $calendar = null,
        private SessionUpsert|\Closure|null $upsert = null,
        private PlannedSessionReconciliation|\Closure|null $reconciliation = null,
        private LessonOverlapCheck|\Closure|null $overlaps = null,
        private AuditPort|\Closure|null $audit = null,
        private EventBus|\Closure|null $events = null,
        private EventRegistry|\Closure|null $registry = null,
    ) {}

    /** @return array{created:int,updated:int,unchanged:int,protected:int,cancelled:int,warnings:list<string>} */
    public function materialize(string $clubId, ?string $from = null, ?string $to = null): array
    {
        RuntimeOwnerAdmission::requireFor('school.sessions.materialize', 'school');

        return DB::transaction(function () use ($clubId, $from, $to): array {
            $club = Club::query()->lockForUpdate()->findOrFail($clubId);
            $schoolId = $club->school_id;
            if ($schoolId !== null) {
                TenantKey::assertColumn(RuntimeOwnerAdmission::resolveCollaborator($this->tenant, TenantContext::class), $schoolId);
            }
            [$start, $end] = $this->window(schoolId: $schoolId, from: $from, to: $to);
            $follow = $schoolId !== null && RuntimeOwnerAdmission::resolveCollaborator($this->settings, SettingsPort::class)->resolve(key: 'clubs.follow_school_calendar', scopeIds: ['school' => $schoolId]) === true;
            /** @var array{created:int,updated:int,unchanged:int,protected:int,cancelled:int,warnings:list<string>} $counts */
            $counts = ['created' => 0, 'updated' => 0, 'unchanged' => 0, 'protected' => 0, 'cancelled' => 0, 'warnings' => []];
            /** @var array<string, true> $expectedKeys */
            $expectedKeys = [];
            for ($date = $start; $date <= $end; $date = $date->add(new DateInterval('P1D'))) {
                $day = $date->format('Y-m-d');
                if (RuntimeOwnerAdmission::resolveCollaborator($this->calendar, CalendarFilter::class)->skips(date: $day, followSchoolCalendar: $follow)) {
                    continue;
                }
                $scheduleRows = fn () => ClubSchedule::query()->where('club_id', $clubId)->where('weekday', (int) $date->format('N'))->where('valid_from', '<=', $day);
                $rows = $scheduleRows()->whereNull('valid_to')->get()
                    ->concat($scheduleRows()->where('valid_to', '>', $day)->get())
                    ->unique(fn (ClubSchedule $schedule): string => $this->stringId($schedule->getKey()));
                foreach ($rows as $row) {
                    $startsAt = new DateTimeImmutable($day.' '.$row->starts_at, $date->getTimezone());
                    $endsAt = new DateTimeImmutable($day.' '.$row->ends_at, $date->getTimezone());
                    $activeMembers = fn () => ClubMember::query()->where('club_id', $clubId)->where('status', 'active')->where('joined_at', '<=', $endsAt);
                    /** @var list<string> $students */
                    $students = array_values(array_unique(array_filter([
                        ...$activeMembers()->whereNull('left_at')->pluck('student_id')->all(),
                        ...$activeMembers()->where('left_at', '>', $startsAt)->pluck('student_id')->all(),
                    ], 'is_string')));
                    $result = RuntimeOwnerAdmission::resolveCollaborator($this->overlaps, LessonOverlapCheck::class)->checkOutcome(schoolId: $schoolId, studentIds: $students, startsAt: $startsAt, endsAt: $endsAt);
                    if ($result->blocksWrite()) {
                        throw new LogicException('Материализация остановлена проверкой пересечения: '.($result->reason ?? $result->outcome));
                    }
                    if ($result->outcome !== 'clear') {
                        $counts['warnings'][] = $result->outcome.':'.($result->reason ?? 'lesson_overlap');
                    }
                    $expectedKeys[$day.'|'.$row->starts_at] = true;
                    $outcome = RuntimeOwnerAdmission::resolveCollaborator($this->upsert, SessionUpsert::class)->write([
                        'club_id' => $clubId, 'schedule_id' => $row->getKey(), 'school_id' => $schoolId, 'date' => $day,
                        'starts_at' => $row->starts_at, 'ends_at' => $row->ends_at, 'room_id' => $row->room_id, 'status' => 'planned',
                    ]);
                    if ($outcome === 'created') {
                        $counts['created']++;
                    } elseif ($outcome === 'updated') {
                        $counts['updated']++;
                    } elseif ($outcome === 'unchanged') {
                        $counts['unchanged']++;
                    } else {
                        $counts['protected']++;
                    }
                }
            }
            $counts['cancelled'] = RuntimeOwnerAdmission::resolveCollaborator($this->reconciliation, PlannedSessionReconciliation::class)->cancelStale(
                clubId: $clubId,
                start: $start,
                end: $end,
                expectedKeys: $expectedKeys,
            );
            RuntimeOwnerAdmission::resolveCollaborator($this->audit, AuditPort::class)->write(new AuditRecord(action: 'club.sessions.materialized', schoolId: $schoolId, objectType: 'club', objectId: $clubId, payload: ['from' => $start->format('Y-m-d'), 'to' => $end->format('Y-m-d'), ...$counts]));
            RuntimeOwnerAdmission::resolveCollaborator($this->events, EventBus::class)->publish(new ClubSessionsMaterialized(tenant: RuntimeOwnerAdmission::resolveCollaborator($this->tenant, TenantContext::class), registry: RuntimeOwnerAdmission::resolveCollaborator($this->registry, EventRegistry::class), payload: ['club_id' => $clubId, 'created' => $counts['created'], 'updated' => $counts['updated']]));

            return $counts;
        });
    }

    /** @return array{DateTimeImmutable, DateTimeImmutable} */
    private function window(?string $schoolId, ?string $from, ?string $to): array
    {
        $platformTimezone = config('app.timezone');
        if (! is_string($platformTimezone)) {
            throw new LogicException('Часовой пояс платформы недоступен.');
        }
        $timezone = new DateTimeZone($platformTimezone);
        $scope = [];
        if ($schoolId !== null) {
            $school = RuntimeOwnerAdmission::resolveCollaborator($this->schools, SchoolReader::class)->get($schoolId);
            $schoolTimezone = $school?->timezone;
            if (! is_string($schoolTimezone)) {
                throw new LogicException('Часовой пояс школы недоступен.');
            }
            $timezone = new DateTimeZone($schoolTimezone);
            $scope = ['school' => $schoolId];
        }
        $horizon = RuntimeOwnerAdmission::resolveCollaborator($this->settings, SettingsPort::class)->resolve(key: 'sch.materialization_horizon_days', scopeIds: $scope);
        if (! is_int($horizon) || $horizon < 1 || $horizon > 90) {
            throw new LogicException('Горизонт материализации невалиден.');
        }
        $today = (new DateTimeImmutable('now', $timezone))->setTime(0, 0);
        $start = $from === null ? $today : (new DateTimeImmutable($from, $timezone))->setTime(0, 0);
        $end = $to === null ? $today->add(new DateInterval("P{$horizon}D")) : (new DateTimeImmutable($to, $timezone))->setTime(0, 0);

        return [$start < $today ? $today : $start, $end > $today->add(new DateInterval("P{$horizon}D")) ? $today->add(new DateInterval("P{$horizon}D")) : $end];
    }

    private function stringId(mixed $id): string
    {
        if (! is_string($id)) {
            throw new LogicException('Идентификатор сетки невалиден.');
        }

        return $id;
    }
}
