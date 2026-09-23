<?php

declare(strict_types=1);

namespace Clubs\Infrastructure\Listeners;

use Clubs\Contracts\ClubMembershipService;
use LogicException;
use Platform\Contracts\EventEnvelopeData;

final readonly class SchoolEnrollmentClosedListener
{
    public function __construct(private ClubMembershipService $memberships) {}

    public function handle(EventEnvelopeData $event): void
    {
        $studentId = $event->payload['student_id'] ?? null;
        if ($event->name !== 'contingent.school_enrollment.closed' || $event->schemaVersion !== 1 || $event->schoolId === null || ! is_string($studentId)) {
            throw new LogicException('Invalid school enrollment closure event.');
        }

        $this->memberships->closeByProcess(studentId: $studentId, schoolId: $event->schoolId, eventName: $event->name);
    }
}
