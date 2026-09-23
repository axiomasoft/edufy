<?php

declare(strict_types=1);

namespace Clubs\Contracts;

interface ClubScheduleWriter
{
    /** @param array{weekday:int,starts_at:string,ends_at:string,valid_from:string,valid_to?:?string,room_id?:?string,place?:?string} $attributes */
    public function open(string $clubId, array $attributes): string;

    public function close(string $scheduleId, string $validTo): void;
}
