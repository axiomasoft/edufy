<?php

declare(strict_types=1);

namespace Notifications\Contracts;

interface PreferenceResolver
{
    /** @return list<NotificationChannel> */
    public function resolve(string $recipientId, NotificationCategory|CategoryKey $category): array;
}
