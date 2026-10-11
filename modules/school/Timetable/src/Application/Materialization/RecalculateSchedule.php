<?php

declare(strict_types=1);

namespace Timetable\Application\Materialization;

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use SchoolOrg\Contracts\ScheduleRecalculator;
use Timetable\Application\Jobs\MaterializeScheduleJob;
use Timetable\Domain\Models\LessonChange;

final readonly class RecalculateSchedule implements ScheduleRecalculator
{
    public function __construct(private TenantContext $tenant) {}

    public function recalculate(string $schoolId, string $from, string $to): void
    {
        $this->tenant->runFor(new TenantKey('school', $schoolId), function () use ($schoolId, $from, $to): void {
            MaterializeScheduleJob::dispatch(schoolId: $schoolId, from: $from, to: $to)->afterCommit();
            // Цель переноса также зависит от календаря и остальных изменений исходного дня.
            LessonChange::query()->where('change_type', 'moved')->where('date', '>=', $from)->where('date', '<=', $to)
                ->orderBy('id')->chunkById(count: 100, callback: function ($moves) use ($schoolId): void {
                    foreach ($moves as $move) {
                        $movedTo = $move->moved_to_date;
                        if ($movedTo === null) {
                            throw new \LogicException('Перенос требует целевую дату.');
                        }

                        $target = $movedTo->toDateString();
                        MaterializeScheduleJob::dispatch(schoolId: $schoolId, from: $target, to: $target)->afterCommit();
                    }
                });
        });
    }
}
