<?php

declare(strict_types=1);

namespace Clubs\Infrastructure\Unavailable;

use Clubs\Application\Ports\School\ScheduleAudience;
use Clubs\Application\Ports\School\ScheduleSource;
use Edufy\Runtime\CapabilityUnavailable;

/** A2.5: school capability is not available in the academy service until pending:C1.1; every call throws before any SQL/IO. */
final class SchoolScheduleSource implements ScheduleSource
{
    public function activeSchoolIds(?string $afterId = null, int $limit = 100): array
    {
        throw new CapabilityUnavailable('academy.school.schedule_source.activeSchoolIds', 'school', 'pending:C1.1');
    }

    public function audiences(array $subjectIds): array
    {
        throw new CapabilityUnavailable('academy.school.schedule_source.audiences', 'school', 'pending:C1.1');
    }

    public function calendar(string $date): array
    {
        throw new CapabilityUnavailable('academy.school.schedule_source.calendar', 'school', 'pending:C1.1');
    }

    public function assertRooms(array $roomIds): void
    {
        throw new CapabilityUnavailable('academy.school.schedule_source.assertRooms', 'school', 'pending:C1.1');
    }

    public function termStartsOn(ScheduleAudience $audience, string $date): string
    {
        throw new CapabilityUnavailable('academy.school.schedule_source.termStartsOn', 'school', 'pending:C1.1');
    }
}
