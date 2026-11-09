<?php

declare(strict_types=1);

namespace SchoolOrg\Contracts;

interface SchoolProcessNotificationPort
{
    /**
     * @param  array<string, mixed>  $payload
     * @return array{dispatched: bool, delivery_ref: string}
     */
    public function dispatchProcessNotification(
        string $schoolId,
        string $processId,
        string $recipientId,
        string $kind,
        string $idempotencyKey,
        string $operationId,
        array $payload,
    ): array;
}
