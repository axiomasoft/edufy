<?php

declare(strict_types=1);

namespace AiCore\Domain\Compliance;

use DateTimeImmutable;
use DateTimeInterface;
use LogicException;

/**
 * Десять рабочих дней считаются по производственному календарю, а не как
 * «плюс 10» или «плюс 14» календарных дней.
 *
 * Праздники: ТК РФ ст. 112.
 * Переносы 2026 года: постановление Правительства РФ от 24.09.2025 № 1466
 * (суббота 3 января → пятница 9 января; воскресенье 4 января → четверг 31 декабря).
 * Совпадение выходного и праздника вне 1–8 января переносит выходной на следующий
 * рабочий день (ст. 112 ТК РФ). Участие в Конвенции СЕ адекватность не создаёт.
 * Год вне названного постановления не приближается.
 */
final class RussianProductionCalendar
{
    public function addWorkingDays(DateTimeInterface $submittedAt, int $workingDays): DateTimeImmutable
    {
        if ($workingDays < 1) {
            throw new LogicException('Срок рассмотрения задаётся положительным числом рабочих дней.');
        }

        $cursor = DateTimeImmutable::createFromInterface($submittedAt)->setTime(hour: 0, minute: 0);
        $remaining = $workingDays;

        while ($remaining > 0) {
            $cursor = $cursor->modify('+1 day');
            $this->assertCovered(date: $cursor);
            if ($this->isWorkingDay(date: $cursor)) {
                $remaining--;
            }
        }

        return $cursor;
    }

    public function isWorkingDay(DateTimeImmutable $date): bool
    {
        $this->assertCovered(date: $date);
        $key = $date->format('Y-m-d');

        if (isset($this->transferredDaysOff()[$key]) || $this->isStatutoryHoliday(date: $date)) {
            return false;
        }

        if (isset($this->postponedDaysOff()[$key])) {
            return false;
        }

        return (int) $date->format('N') < 6;
    }

    public function assertCovered(DateTimeImmutable $date): void
    {
        if ($date->format('Y') !== '2026') {
            throw new LogicException('Производственный календарь вне постановления № 1466 не вычисляется приближением.');
        }
    }

    /** @return array<string, true> */
    private function transferredDaysOff(): array
    {
        return [
            '2026-01-09' => true,
            '2026-12-31' => true,
        ];
    }

    /** @return array<string, true> */
    private function postponedDaysOff(): array
    {
        $days = [];

        foreach ($this->statutoryDates() as $holiday) {
            $monthDay = $holiday->format('m-d');
            if ($monthDay >= '01-01' && $monthDay <= '01-08') {
                continue;
            }
            if ((int) $holiday->format('N') < 6) {
                continue;
            }

            $cursor = $holiday;
            do {
                $cursor = $cursor->modify('+1 day');
            } while ((int) $cursor->format('N') >= 6 || $this->isStatutoryHoliday(date: $cursor));

            $days[$cursor->format('Y-m-d')] = true;
        }

        return $days;
    }

    private function isStatutoryHoliday(DateTimeImmutable $date): bool
    {
        $monthDay = $date->format('m-d');

        return in_array($monthDay, ['01-01', '01-02', '01-03', '01-04', '01-05', '01-06', '01-07', '01-08', '02-23', '03-08', '05-01', '05-09', '06-12', '11-04'], true);
    }

    /** @return list<DateTimeImmutable> */
    private function statutoryDates(): array
    {
        $dates = [];
        foreach (['01-01', '01-02', '01-03', '01-04', '01-05', '01-06', '01-07', '01-08', '02-23', '03-08', '05-01', '05-09', '06-12', '11-04'] as $monthDay) {
            $dates[] = new DateTimeImmutable('2026-'.$monthDay);
        }

        return $dates;
    }
}
