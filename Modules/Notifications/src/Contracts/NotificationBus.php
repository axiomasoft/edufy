<?php

declare(strict_types=1);

namespace Notifications\Contracts;

use Identity\Domain\Models\User;
use Notifications\Domain\Enums\NotificationCategory;
use Notifications\Domain\Models\Notification;

interface NotificationBus
{
    /** @param array<string, mixed> $payload */
    public function notify(User $user, NotificationCategory $category, array $payload, ?string $schoolId = null): Notification;
}
