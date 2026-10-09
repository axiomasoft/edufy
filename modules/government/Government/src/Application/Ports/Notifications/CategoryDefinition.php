<?php

declare(strict_types=1);

namespace Government\Application\Ports\Notifications;

/** Local consumer copy of Notifications/Contracts/CategoryDefinition (owner: notifications); disposition pending:B5.1 (A2.5). */
final readonly class CategoryDefinition
{
    /** @param list<NotificationChannel> $allowedChannels */
    public function __construct(
        public CategoryKey $key,
        public array $allowedChannels,
        public string $description,
        public bool $isCrisisFloor = false,
        public bool $defaultEnabled = true,
        public bool $isActive = true,
    ) {
        if ($allowedChannels === [] || ($isCrisisFloor && (! in_array(NotificationChannel::InApp, $allowedChannels, true) || ! $defaultEnabled || ! $isActive))) {
            throw new \InvalidArgumentException('Invalid category channels or mandatory crisis floor.');
        }
    }
}
