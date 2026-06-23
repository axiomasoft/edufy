<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Actions\Lesson\MarkLessonMissedAction;
use Illuminate\Console\Command;

/**
 * Фоновая команда жизненного цикла урока: переводит просроченные плановые уроки в missed.
 * Окно ожидания берётся из config('edufy.lessons.missed_after_minutes'): урок считается
 * пропущенным, если scheduled_at старше, чем now минус окно. Запускается по расписанию
 * (см. routes/console.php) — поэтому идемпотентность обеспечивает сам Action (FSM-гейт).
 */
final class MarkMissedLessonsCommand extends Command
{
    protected $signature = 'lessons:mark-missed';

    protected $description = 'Перевести просроченные плановые уроки (scheduled) в missed по истечении окна ожидания';

    public function handle(MarkLessonMissedAction $action): int
    {
        $windowMinutes = (int) config('edufy.lessons.missed_after_minutes', 15);

        $missedCount = $action->execute(before: now()->subMinutes($windowMinutes));

        $this->info("Переведено в missed уроков: {$missedCount}.");

        return self::SUCCESS;
    }
}
