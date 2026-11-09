<?php

declare(strict_types=1);

namespace Identity\Contracts;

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
