<?php

declare(strict_types=1);

namespace Notifications\Infrastructure\Unavailable;

use DateTimeImmutable;
use Edufy\Runtime\CapabilityUnavailable;
use Notifications\Application\Ports\School\NotificationAudienceReader;

/** A2.4: school capability is not available in the notifications service until pending:C1.1; every call throws before any SQL/IO. */
final class SchoolNotificationAudienceReader implements NotificationAudienceReader
{
    public function parentVisibilityDueAt(string $visibility, string $entityId): ?DateTimeImmutable
    {
        throw new CapabilityUnavailable('notifications.school.notification_audience_reader.parentVisibilityDueAt', 'school', 'pending:C1.1');
    }

    public function studentsForLesson(string $sessionId): array
    {
        throw new CapabilityUnavailable('notifications.school.notification_audience_reader.studentsForLesson', 'school', 'pending:C1.1');
    }

    public function studentsForAssignment(string $assignmentId): array
    {
        throw new CapabilityUnavailable('notifications.school.notification_audience_reader.studentsForAssignment', 'school', 'pending:C1.1');
    }
}
