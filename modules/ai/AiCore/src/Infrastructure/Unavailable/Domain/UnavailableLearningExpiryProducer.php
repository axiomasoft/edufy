<?php

declare(strict_types=1);

namespace AiCore\Infrastructure\Unavailable\Domain;

use AiCore\Contracts\Lifecycle\LearningExpiryProducerPort;
use Edufy\Runtime\CapabilityUnavailable;

final readonly class UnavailableLearningExpiryProducer implements LearningExpiryProducerPort
{
    public function settleTaskReservationOnExpiry(
        string $taskId,
        string $decision,
    ): array {
        throw new CapabilityUnavailable(
            'ai.commerce.expiry_reservation_settlement',
            'commerce',
            'ld9_learning_expiry_producer_unavailable',
        );
    }

    public function submitExpiryNotificationIntent(
        string $deliveryKey,
        string $studentId,
        int $expiryEpoch,
        array $recipientIds,
        int $visibilityRevision,
    ): array {
        throw new CapabilityUnavailable(
            'ai.notifications.learning_expiry_notice',
            'notifications',
            'ld9_learning_expiry_producer_unavailable',
        );
    }

    public function queryExpiryNotificationStatus(string $deliveryKey): array
    {
        throw new CapabilityUnavailable(
            'ai.notifications.learning_expiry_notice_status',
            'notifications',
            'ld9_learning_expiry_producer_unavailable',
        );
    }
}
