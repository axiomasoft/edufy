<?php

declare(strict_types=1);

namespace AiCore\Contracts\Lifecycle;

/**
 * LD9: External billium reservation settlement and notifications once-only learning expiry notice producer port (I23).
 */
interface LearningExpiryProducerPort
{
    /**
     * @return array{
     *     status: 'captured'|'released'|'already_settled',
     *     settlement_ref: string
     * }
     */
    public function settleTaskReservationOnExpiry(
        string $taskId,
        string $decision,
    ): array;

    /**
     * @param  list<string>  $recipientIds
     * @return array{
     *     intent_id: string,
     *     state: string,
     *     delivery_key: string
     * }
     */
    public function submitExpiryNotificationIntent(
        string $deliveryKey,
        string $studentId,
        int $expiryEpoch,
        array $recipientIds,
        int $visibilityRevision,
    ): array;

    /**
     * @return array{
     *     state: 'absent'|'pending'|'confirmed'|'failed',
     *     intent_id: ?string
     * }
     */
    public function queryExpiryNotificationStatus(string $deliveryKey): array;
}
