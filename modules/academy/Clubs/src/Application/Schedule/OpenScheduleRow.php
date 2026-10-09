<?php

declare(strict_types=1);

namespace Clubs\Application\Schedule;

use Clubs\Contracts\ClubScheduleWriter;
use Clubs\Domain\Models\Club;
use Clubs\Domain\Models\ClubSchedule;
use Illuminate\Support\Facades\DB;
use LogicException;

final readonly class OpenScheduleRow implements ClubScheduleWriter
{
    public function __construct(private ScheduleOverlapPredicate $overlaps, private CloseScheduleRow $closer) {}

    public function open(string $clubId, array $attributes): string
    {
        $this->assertAttributes(attributes: $attributes);

        return DB::transaction(function () use ($clubId, $attributes): string {
            $club = Club::query()->findOrFail($clubId);
            $this->assertNoOverlap(clubId: $clubId, attributes: $attributes);
            $schedule = ClubSchedule::query()->create([
                'club_id' => $clubId,
                'school_id' => $club->getAttribute('school_id'),
                ...$attributes,
            ]);

            $id = $schedule->getKey();
            if (! is_string($id)) {
                throw new LogicException('Идентификатор строки сетки невалиден.');
            }

            return $id;
        });
    }

    public function close(string $scheduleId, string $validTo): void
    {
        $this->closer->close(scheduleId: $scheduleId, validTo: $validTo);
    }

    /** @param array{weekday:int,starts_at:string,ends_at:string,valid_from:string,valid_to?:?string,room_id?:?string,place?:?string} $attributes */
    private function assertNoOverlap(string $clubId, array $attributes): void
    {
        if ($this->overlaps->exists(
            clubId: $clubId,
            weekday: $attributes['weekday'],
            startsAt: $attributes['starts_at'],
            endsAt: $attributes['ends_at'],
            validFrom: $attributes['valid_from'],
            validTo: $attributes['valid_to'] ?? null,
        )) {
            throw new LogicException('Расписание секции пересекается с действующей строкой сетки.');
        }
    }

    /** @param array<string, mixed> $attributes */
    private function assertAttributes(array $attributes): void
    {
        if (! isset($attributes['weekday'], $attributes['starts_at'], $attributes['ends_at'], $attributes['valid_from'])
            || ! is_int($attributes['weekday']) || $attributes['weekday'] < 1 || $attributes['weekday'] > 7
            || ! is_string($attributes['starts_at']) || ! is_string($attributes['ends_at'])
            || ! is_string($attributes['valid_from']) || $attributes['starts_at'] >= $attributes['ends_at']
            || (array_key_exists('valid_to', $attributes) && $attributes['valid_to'] !== null && (! is_string($attributes['valid_to']) || $attributes['valid_to'] <= $attributes['valid_from']))) {
            throw new LogicException('Строка расписания секции невалидна.');
        }
    }
}
