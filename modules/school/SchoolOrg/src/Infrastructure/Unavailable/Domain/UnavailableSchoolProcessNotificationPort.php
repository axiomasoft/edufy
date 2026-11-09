<?php

declare(strict_types=1);

namespace SchoolOrg\Infrastructure\Unavailable\Domain;

use Edufy\Runtime\CapabilityUnavailable;
use SchoolOrg\Contracts\SchoolProcessNotificationPort;

final readonly class UnavailableSchoolProcessNotificationPort implements SchoolProcessNotificationPort
{
    public function dispatchProcessNotification(
        string $schoolId,
        string $processId,
        string $recipientId,
        string $kind,
        string $idempotencyKey,
        string $operationId,
        array $payload,
    ): array {
        throw new CapabilityUnavailable(
            'school.process.notifications',
            'school',
            'school_process_notification_delivery_unavailable',
        );
    }
}
