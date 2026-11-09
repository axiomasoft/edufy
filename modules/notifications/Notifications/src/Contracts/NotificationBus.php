<?php

declare(strict_types=1);

namespace Notifications\Contracts;

use DateTimeImmutable;

interface NotificationBus
{
    /** @param array<string, mixed> $payload */
    public function notify(string $recipientId, NotificationCategory|CategoryKey $category, array $payload, ?string $schoolId = null): NotificationData;

    /** @param list<NotificationChannel> $channels */
    public function enqueueDigest(string $recipientId, ?string $schoolId, string $notificationId, DateTimeImmutable $notificationCreatedAt, DateTimeImmutable $windowStartsAt, DateTimeImmutable $windowEndsAt, array $channels): int;

    public function sweepDigestIntents(int $limit = 100): int;

    /** @param array<string, mixed> $payload */
    public function deferParentNotification(string $parentId, string $schoolId, NotificationCategory|CategoryKey $category, array $payload, DateTimeImmutable $dueAt, string $visibility, string $entityId): void;
}
