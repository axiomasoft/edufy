<?php

declare(strict_types=1);

namespace Notifications\Contracts;

use DateTimeImmutable;
use Identity\Domain\Models\User;
use Notifications\Domain\Enums\NotificationCategory;
use Notifications\Domain\Enums\NotificationChannel;
use Notifications\Domain\Models\Notification;

interface NotificationBus
{
    /** @param array<string, mixed> $payload */
    public function notify(User $user, NotificationCategory $category, array $payload, ?string $schoolId = null): Notification;

    /** @param list<NotificationChannel> $channels */
    public function enqueueDigest(string $recipientId, ?string $schoolId, string $notificationId, DateTimeImmutable $notificationCreatedAt, DateTimeImmutable $windowStartsAt, DateTimeImmutable $windowEndsAt, array $channels): int;

    public function sweepDigestIntents(int $limit = 100): int;

    /** @param array<string, mixed> $payload */
    public function deferParentNotification(string $parentId, string $schoolId, NotificationCategory $category, array $payload, DateTimeImmutable $dueAt, string $visibility, string $entityId): void;
}
