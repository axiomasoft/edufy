<?php

declare(strict_types=1);

namespace Notifications\Contracts;

use Identity\Domain\Models\User;
use Notifications\Domain\Enums\NotificationCategory;
use Notifications\Domain\Enums\NotificationChannel;

interface PreferenceResolver
{
    /** @return list<NotificationChannel> */
    public function resolve(User $user, NotificationCategory $category): array;
}
