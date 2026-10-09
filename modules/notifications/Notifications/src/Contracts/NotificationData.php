<?php

declare(strict_types=1);

namespace Notifications\Contracts;

use DateTimeImmutable;

/** Снимок уведомления; ORM и составной ключ партиции остаются у владельца. */
final readonly class NotificationData
{
    /** @param array<string, mixed> $payload */
    public function __construct(
        public string $id,
        public DateTimeImmutable $createdAt,
        public string $recipientId,
        public string $category,
        public array $payload,
        public ?string $schoolId,
        public bool $deliveredInDigest = false,
    ) {}
}
