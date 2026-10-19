<?php

declare(strict_types=1);

namespace Journal\Contracts;

final readonly class PlannedSession
{
    public function __construct(
        public string $classSubjectId,
        public ?string $classId,
        public ?string $groupId,
        public ?string $timetableEntryId,
        public ?string $periodId,
        public ?string $plannedTeacherId,
        public ?string $roomId,
        public string $status = 'planned',
        public string $deliveryMode = 'onsite',
    ) {}
}
