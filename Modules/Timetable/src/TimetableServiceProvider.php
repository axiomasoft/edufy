<?php

namespace Timetable;

use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use Platform\Contracts\DataLifecycleRegistry;
use SchoolOrg\Contracts\ScheduleRecalculator;
use Timetable\Application\Materialization\RecalculateSchedule;
use Timetable\Application\Materialization\ScheduleSlotReader;
use Timetable\Application\TimetableWriter;
use Timetable\Contracts\ScheduleSlots;
use Timetable\Contracts\TimetableWriter as TimetableWriterContract;
use Timetable\Domain\Models\LessonChange;
use Timetable\Domain\Models\TimetableEntry;
use Timetable\Infrastructure\Erasure\TimetableRetainHandler;

// Contracts is the only public module surface. Actions are external entry points;
// Services are internal. Use the Action and Service suffixes respectively.
final class TimetableServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(abstract: ScheduleRecalculator::class, concrete: RecalculateSchedule::class);
        $this->app->bind(abstract: ScheduleSlots::class, concrete: ScheduleSlotReader::class);
        $this->app->scoped(abstract: TimetableWriterContract::class, concrete: TimetableWriter::class);
    }

    public function boot(): void
    {
        $this->app->make(DataLifecycleRegistry::class)->registerErasure(contour: 'sch_archive', handler: TimetableRetainHandler::class, models: [TimetableEntry::class, LessonChange::class], retentionBasis: 'DP-08 §2.3: учебная история и доказательства консента; автоматический каскад прошлых фактов запрещён.');

        foreach (['saved', 'deleted'] as $verb) {
            foreach ([TimetableEntry::class, LessonChange::class] as $model) {
                Event::listen('eloquent.'.$verb.': '.$model, function ($row): void {
                    $recalculator = $this->app->make(ScheduleRecalculator::class);
                    if ($row instanceof TimetableEntry) {
                        $recalculator->recalculate(schoolId: $row->school_id, from: $row->valid_from->toDateString(), to: ($row->valid_to ?? now()->addDays(90))->toDateString());
                        if ($row->getOriginal('valid_from') !== null) {
                            $recalculator->recalculate(schoolId: $row->school_id, from: $row->getOriginal('valid_from')->toDateString(), to: ($row->getOriginal('valid_to') ?? now()->addDays(90))->toDateString());
                        }
                    } else {
                        foreach ([$row->date, $row->moved_to_date, $row->getOriginal('date'), $row->getOriginal('moved_to_date')] as $date) {
                            if ($date !== null) {
                                $recalculator->recalculate(schoolId: $row->school_id, from: $date->toDateString(), to: $date->toDateString());
                            }
                        }
                    }
                });
            }
        }
        $modulePath = dirname(__DIR__);

        if (is_file($modulePath.'/routes.php')) {
            $this->loadRoutesFrom($modulePath.'/routes.php');
        }

        if (is_dir($modulePath.'/database/migrations')) {
            $this->loadMigrationsFrom($modulePath.'/database/migrations');
        }
    }
}
