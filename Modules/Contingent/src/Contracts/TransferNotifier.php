<?php

declare(strict_types=1);

namespace Contingent\Contracts;

interface TransferNotifier
{
    /**
     * @param  list<string>  $userIds
     * @param  array<string, string>  $payload
     */
    public function notifyRecipients(array $userIds, array $payload, string $schoolId): void;
}
