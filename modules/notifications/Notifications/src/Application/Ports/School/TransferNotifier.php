<?php

declare(strict_types=1);

namespace Notifications\Application\Ports\School;

/** Local consumer copy of Contingent/Contracts/TransferNotifier (owner: school); disposition pending:C1.2 (A2.4). */
interface TransferNotifier
{
    /**
     * @param  list<string>  $userIds
     * @param  array<string, string>  $payload
     */
    public function notifyRecipients(array $userIds, array $payload, string $schoolId): void;
}
