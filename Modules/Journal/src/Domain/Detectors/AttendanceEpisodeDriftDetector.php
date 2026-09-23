<?php

declare(strict_types=1);

namespace Journal\Domain\Detectors;

use Journal\Domain\Queries\EpisodeDriftDetector;

final readonly class AttendanceEpisodeDriftDetector
{
    public function __construct(private EpisodeDriftDetector $detector) {}

    /** @return list<string> Attendance row IDs outside their absence-episode boundaries. */
    public function attendanceIds(): array
    {
        return $this->detector->ids();
    }
}
