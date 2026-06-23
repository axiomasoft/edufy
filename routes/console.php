<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Раз в минуту добиваем просроченные плановые уроки в missed. Команда идемпотентна
// (FSM-гейт scheduled→missed), поэтому частый прогон безопасен; минута даёт реакцию,
// близкую к окну ожидания edufy.lessons.missed_after_minutes.
Schedule::command('lessons:mark-missed')
    ->everyMinute()
    ->withoutOverlapping();
