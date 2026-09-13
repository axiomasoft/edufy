<?php

namespace SchoolOrg;

use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use SchoolOrg\Contracts\ClassSubjectStudentReader;
use SchoolOrg\Contracts\HomeroomClassReader;
use SchoolOrg\Contracts\JournalSubjectReader;
use SchoolOrg\Contracts\ScheduleRecalculator;
use SchoolOrg\Contracts\ScheduleSource;
use SchoolOrg\Contracts\SchoolClassReader;
use SchoolOrg\Contracts\SchoolReader;
use SchoolOrg\Domain\Models\CalendarDay;
use SchoolOrg\Infrastructure\ClassSubjectStudentEloquentReader;
use SchoolOrg\Infrastructure\HomeroomClassEloquentReader;
use SchoolOrg\Infrastructure\ScheduleSourceReader;
use SchoolOrg\Infrastructure\SchoolClassEloquentReader;
use SchoolOrg\Infrastructure\SchoolEloquentReader;

// Contracts is the only public module surface. Actions are external entry points;
// Services are internal. Use the Action and Service suffixes respectively.
final class SchoolOrgServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(abstract: JournalSubjectReader::class, concrete: Infrastructure\JournalSubjectReader::class);
        $this->app->bind(abstract: ScheduleSource::class, concrete: ScheduleSourceReader::class);
        $this->app->bind(abstract: ClassSubjectStudentReader::class, concrete: ClassSubjectStudentEloquentReader::class);
        $this->app->bind(abstract: HomeroomClassReader::class, concrete: HomeroomClassEloquentReader::class);
        $this->app->bind(abstract: SchoolReader::class, concrete: SchoolEloquentReader::class);
        $this->app->bind(abstract: SchoolClassReader::class, concrete: SchoolClassEloquentReader::class);
    }

    public function boot(): void
    {
        foreach (['saved', 'deleted'] as $verb) {
            Event::listen('eloquent.'.$verb.': '.CalendarDay::class, function ($day): void {
                $date = $day->date->toDateString();
                $this->app->make(ScheduleRecalculator::class)->recalculate(schoolId: $day->school_id, from: $date, to: $date);
                if ($day->getOriginal('date') !== null && $day->getOriginal('date')->toDateString() !== $date) {
                    $old = $day->getOriginal('date')->toDateString();
                    $this->app->make(ScheduleRecalculator::class)->recalculate(schoolId: $day->school_id, from: $old, to: $old);
                }
            });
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
