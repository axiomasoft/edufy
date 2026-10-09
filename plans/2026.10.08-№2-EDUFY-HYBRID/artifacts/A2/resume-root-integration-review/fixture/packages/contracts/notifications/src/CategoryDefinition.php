<?php

declare(strict_types=1);

namespace Notifications\Contracts;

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
