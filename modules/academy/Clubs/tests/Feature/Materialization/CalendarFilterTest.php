<?php

declare(strict_types=1);

use Clubs\Application\Materialization\CalendarFilter;
use Clubs\Application\Ports\School\ScheduleCalendarDay;
use Clubs\Application\Ports\School\ScheduleSource;

afterEach(function (): void {
    Mockery::close();
});

it('skips a global holiday only when a school club elected to follow its calendar', function (): void {
    $source = Mockery::mock(ScheduleSource::class);
    $source->shouldReceive('calendar')->once()->with('2026-09-08')->andReturn([
        new ScheduleCalendarDay(type: 'holiday', weekday: null, grade: null, classId: null),
    ]);

    expect((new CalendarFilter($source))->skips('2026-09-08', true))->toBeTrue();
});

it('does not read the calendar when following it is disabled', function (): void {
    $source = Mockery::mock(ScheduleSource::class);
    $source->shouldNotReceive('calendar');

    expect((new CalendarFilter($source))->skips('2026-09-08', false))->toBeFalse();
});
