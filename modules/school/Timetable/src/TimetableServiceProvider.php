<?php

declare(strict_types=1);

namespace Timetable;

use Carbon\CarbonInterface;
use Edufy\Kernel\Lifecycle\LifecycleRegistrar;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use SchoolOrg\Contracts\ScheduleRecalculator;
use SchoolOrg\Contracts\TimetableAttendanceMaterializationReader;
use Timetable\Application\Materialization\RecalculateSchedule;
use Timetable\Application\Materialization\ScheduleSlotReader;
use Timetable\Application\Ports\Platform\SettingsPort;
use Timetable\Application\TimetableWriter;
use Timetable\Contracts\LessonWindowReader;
use Timetable\Contracts\ScheduleSlots;
use Timetable\Contracts\TimetableWriter as TimetableWriterContract;
use Timetable\Domain\Models\LessonChange;
use Timetable\Domain\Models\TimetableEntry;
use Timetable\Infrastructure\Erasure\TimetableRetainHandler;
use Timetable\Infrastructure\Settings\PolicySnapshotSettings;

// Contracts is the only public module surface. Neighbor modules depend on Contracts,
// not this module's Application. Operations are verb+object without an Action suffix; Services stay internal.
final class TimetableServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->registerUnavailableAdapters();
        $this->app->bind(abstract: ScheduleRecalculator::class, concrete: RecalculateSchedule::class);
        $this->app->bind(abstract: ScheduleSlots::class, concrete: ScheduleSlotReader::class);
        $this->app->bind(abstract: TimetableAttendanceMaterializationReader::class, concrete: Application\Materialization\TimetableAttendanceMaterializationEloquentReader::class);
        $this->app->scoped(abstract: TimetableWriterContract::class, concrete: TimetableWriter::class);
        $this->app->scoped(abstract: LessonWindowReader::class, concrete: Infrastructure\LessonWindowReader::class);
        $this->app->bindIf(Contracts\LessonSchedulePolicyPort::class, Infrastructure\Unavailable\Domain\UnavailableLessonSchedulePolicy::class);
        $this->app->scoped(abstract: Contracts\LessonScheduleSlotReader::class, concrete: Infrastructure\LessonScheduleSlotEloquentReader::class);
    }

    public function boot(): void
    {
        $this->app->make(LifecycleRegistrar::class)->registerErasure(contour: 'sch_archive', handler: TimetableRetainHandler::class, models: [TimetableEntry::class, LessonChange::class], retentionBasis: 'DP-08 §2.3: учебная история и доказательства консента; автоматический каскад прошлых фактов запрещён.');

        foreach (['saved', 'deleted'] as $verb) {
            foreach ([TimetableEntry::class, LessonChange::class] as $model) {
                Event::listen('eloquent.'.$verb.': '.$model, function (TimetableEntry|LessonChange $row): void {
                    $recalculator = $this->app->make(ScheduleRecalculator::class);
                    if ($row instanceof TimetableEntry) {
                        $recalculator->recalculate(schoolId: $row->school_id, from: $row->valid_from->toDateString(), to: ($row->valid_to ?? now()->addDays(90))->toDateString());
                        $originalFrom = $row->getOriginal('valid_from');
                        if ($originalFrom instanceof CarbonInterface) {
                            $originalTo = $row->getOriginal('valid_to');
                            $recalculator->recalculate(
                                schoolId: $row->school_id,
                                from: $originalFrom->toDateString(),
                                to: ($originalTo instanceof CarbonInterface ? $originalTo : now()->addDays(90))->toDateString(),
                            );
                        }
                    } else {
                        foreach ([$row->date, $row->moved_to_date, $row->getOriginal('date'), $row->getOriginal('moved_to_date')] as $date) {
                            if ($date instanceof CarbonInterface) {
                                $recalculator->recalculate(schoolId: $row->school_id, from: $date->toDateString(), to: $date->toDateString());
                            }
                        }
                    }
                });
            }
        }
        $modulePath = dirname(__DIR__);

        // the module's console commands and schedules belong to the school service (as Platform's do in its own).
        if (is_file($modulePath.'/routes/console.php')) {
            require $modulePath.'/routes/console.php';
        }
        if (is_file($modulePath.'/routes.php')) {
            $this->loadRoutesFrom($modulePath.'/routes.php');
        }

        if (is_dir($modulePath.'/database/migrations')) {
            $this->loadMigrationsFrom($modulePath.'/database/migrations');
        }
    }

    /** Foreign consumer ports default to named CapabilityUnavailable adapters until their owning protocol is configured. */
    private function registerUnavailableAdapters(): void
    {
        $this->app->bind(SettingsPort::class, PolicySnapshotSettings::class);
    }
}
