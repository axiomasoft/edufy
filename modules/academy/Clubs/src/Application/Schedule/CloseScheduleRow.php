<?php

declare(strict_types=1);

namespace Clubs\Application\Schedule;

use Clubs\Domain\Models\ClubSchedule;
use Illuminate\Support\Facades\DB;
use LogicException;

final class CloseScheduleRow
{
    public function close(string $scheduleId, string $validTo): void
    {
        DB::transaction(function () use ($scheduleId, $validTo): void {
            $schedule = ClubSchedule::query()->lockForUpdate()->findOrFail($scheduleId);
            if ($schedule->getAttribute('valid_to') !== null) {
                throw new LogicException('Закрытую строку сетки нельзя переоткрыть или закрыть повторно.');
            }
            if ($validTo <= $schedule->valid_from->format('Y-m-d')) {
                throw new LogicException('Дата закрытия должна быть позже даты открытия строки сетки.');
            }

            $schedule->forceFill(['valid_to' => $validTo])->save();
        });
    }
}
