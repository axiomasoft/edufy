<?php

declare(strict_types=1);

namespace Notifications\Application\Ports\School;

/** Local consumer copy of Contingent/Contracts/TransferNotifier (owner: school); availability follows the configured owner protocol. */
interface TransferNotifier
{
    /**
     * @param  list<string>  $userIds
     * @param  array<string, string>  $payload
     */
    public function notifyRecipients(array $userIds, array $payload, string $schoolId): void;
}
