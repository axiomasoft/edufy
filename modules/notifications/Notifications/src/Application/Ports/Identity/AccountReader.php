<?php

declare(strict_types=1);

namespace Notifications\Application\Ports\Identity;

/** Local consumer copy of Identity/Contracts/AccountReader (owner: identity); disposition pending:B2.1 (A2.4). */
interface AccountReader
{
    /**
     * @param  list<string>  $userIds
     * @return list<string> Живые адресаты, включая бывших участников школ.
     */
    public function notificationRecipientIds(array $userIds): array;

    public function exists(string $userId): bool;

    public function isPlatformAdministrator(string $userId): bool;
}
