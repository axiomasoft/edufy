<?php

declare(strict_types=1);

namespace Contingent\Application\Ports\Identity;

/** Local consumer copy of Identity/Contracts/AccountReader (owner: identity); owning Identity protocol pending. */
interface AccountReader
{
    /**
     * @param  list<string>  $userIds
     * @return list<string> Живые адресаты, включая бывших участников школ.
     */
    public function notificationRecipientIds(array $userIds): array;

    public function exists(string $userId): bool;

    public function isPlatformAdministrator(string $userId): bool;

    /**
     * Pre-fetch (D-22): read these accounts' identity facts before a transaction or state machine opens.
     *
     * @param  list<string>  $userIds
     */
    public function prefetch(array $userIds): void;
}
