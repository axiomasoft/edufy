<?php

declare(strict_types=1);

namespace Contingent\Infrastructure\Unavailable;

use Contingent\Contracts\TransferNotifier;
use Edufy\Runtime\CapabilityUnavailable;

/**
 * Review A F2 (surfaced once StateMachinePort is bound, R2): transfer notifications are delivered by the notifications
 * owner (notifications.intents.submit) — not available in the school service until pending:B5.1; every call throws
 * before any SQL/IO.
 */
final class NotificationsTransferNotifier implements TransferNotifier
{
    public function notifyRecipients(array $userIds, array $payload, string $schoolId): void
    {
        throw new CapabilityUnavailable('school.notifications.transfer_notifier.notify_recipients', 'notifications', 'pending:B5.1');
    }
}
