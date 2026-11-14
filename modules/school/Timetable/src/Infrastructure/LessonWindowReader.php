<?php

declare(strict_types=1);

namespace Timetable\Infrastructure;

use DateTimeImmutable;
use DateTimeZone;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use LogicException;
use SchoolOrg\Contracts\SchoolReader;
use Timetable\Application\Materialization\BuildSessionCandidates;
use Timetable\Application\Ports\Platform\SettingsPort;
use Timetable\Contracts\LessonPeriodRequest;
use Timetable\Contracts\LessonWindowData;
use Timetable\Contracts\LessonWindowReader as LessonWindowReaderContract;
use Timetable\Contracts\LessonWindowReadResult;
use Timetable\Domain\Models\Period;

final readonly class LessonWindowReader implements LessonWindowReaderContract
{
    public function __construct(private TenantContext $tenant, private SchoolReader $schools, private SettingsPort $settings, private BuildSessionCandidates $candidates) {}

    public function effectiveForInterval(string $schoolId, DateTimeImmutable $startsAt, DateTimeImmutable $endsAt): LessonWindowReadResult
    {
        $this->assertContext(schoolId: $schoolId, startsAt: $startsAt, endsAt: $endsAt);

        $school = $this->schools->get($schoolId);
        if ($school === null) {
            return new LessonWindowReadResult(complete: false, lessons: [], reason: 'unknown_timezone');
        }
        $parity = $this->settings->resolve(key: 'sch.week_parity_rule', scopeIds: ['school' => $schoolId]);
        if (! in_array($parity, ['iso_calendar_week', 'term_relative'], true)) {
            return new LessonWindowReadResult(complete: false, lessons: [], reason: 'incomplete_schedule');
        }
        try {
            $timezone = new DateTimeZone($school->timezone);
            $first = $startsAt->setTimezone($timezone)->setTime(0, 0);
            $last = $endsAt->modify('-1 second')->setTimezone($timezone)->setTime(0, 0);
            $rows = [];
            for ($date = $first; $date <= $last; $date = $date->modify('+1 day')) {
                $candidates = $this->candidates->forDate(date: $date->format('Y-m-d'), parityRule: $parity);
                $periods = Period::query()->where('school_id', $schoolId)->whereIn('id', array_values(array_filter(array_map(fn ($candidate) => $candidate->periodId, $candidates))))->get()->keyBy('id');
                foreach ($candidates as $candidate) {
                    $period = $periods->get($candidate->periodId);
                    if ($period === null) {
                        return new LessonWindowReadResult(complete: false, lessons: [], reason: 'unknown_period_time');
                    }
                    $starts = new DateTimeImmutable($date->format('Y-m-d').' '.$period->starts_at, $timezone);
                    $ends = new DateTimeImmutable($date->format('Y-m-d').' '.$period->ends_at, $timezone);
                    if ($starts < $ends && $starts < $endsAt && $ends > $startsAt) {
                        $rows[] = new LessonWindowData(classSubjectId: $candidate->classSubjectId, date: $date->format('Y-m-d'), periodId: $candidate->periodId, classId: $candidate->classId, groupId: $candidate->groupId, status: $candidate->status, startsAt: $starts, endsAt: $ends);
                    }
                }
            }

            return new LessonWindowReadResult(complete: true, lessons: $rows);
        } catch (\Throwable) {
            return new LessonWindowReadResult(complete: false, lessons: [], reason: 'incomplete_schedule');
        }
    }

    public function periodWindows(string $schoolId, array $requests): LessonWindowReadResult
    {
        $this->assertContext(schoolId: $schoolId, startsAt: new DateTimeImmutable('2000-01-01T00:00:00Z'), endsAt: new DateTimeImmutable('2000-01-02T00:00:00Z'));
        $school = $this->schools->get($schoolId);
        if ($school === null) {
            return new LessonWindowReadResult(complete: false, lessons: [], reason: 'unknown_timezone');
        }
        $timezone = new DateTimeZone($school->timezone);
        $periods = Period::query()->where('school_id', $schoolId)->whereIn('id', array_map(fn (LessonPeriodRequest $request): string => $request->periodId, $requests))->get()->keyBy('id');
        $rows = [];
        foreach ($requests as $request) {
            $period = $periods->get($request->periodId);
            if ($period === null) {
                return new LessonWindowReadResult(complete: false, lessons: [], reason: 'unknown_period_time');
            }
            $starts = new DateTimeImmutable($request->date.' '.$period->starts_at, $timezone);
            $ends = new DateTimeImmutable($request->date.' '.$period->ends_at, $timezone);
            if ($starts >= $ends) {
                return new LessonWindowReadResult(complete: false, lessons: [], reason: 'unknown_period_time');
            }
            $rows[] = new LessonWindowData(classSubjectId: null, date: $request->date, periodId: $request->periodId, classId: null, groupId: null, status: 'planned', startsAt: $starts, endsAt: $ends);
        }

        return new LessonWindowReadResult(complete: true, lessons: $rows);
    }

    private function assertContext(string $schoolId, DateTimeImmutable $startsAt, DateTimeImmutable $endsAt): void
    {
        if ($startsAt >= $endsAt || $this->tenant->isPlatform() || $this->tenant->key()->storedId() !== $schoolId) {
            throw new LogicException('Чтение окон уроков требует совпадающий школьный контекст и валидный интервал.');
        }
        TenantKey::assertColumn($this->tenant, $schoolId);
    }
}
