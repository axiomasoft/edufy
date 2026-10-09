<?php

declare(strict_types=1);

namespace Social\Infrastructure\Notifications;

use Social\Application\Ports\Notifications\CategoryDefinition;
use Social\Application\Ports\Notifications\CategoryKey;
use Social\Application\Ports\Notifications\CategoryRegistrar;
use Social\Application\Ports\Notifications\CategoryRegistry;
use Social\Application\Ports\Notifications\NotificationChannel;

final readonly class RegisterCategories implements CategoryRegistrar
{
    public function register(CategoryRegistry $registry): void
    {
        $registry->register(definition: new CategoryDefinition(key: new CategoryKey('social'), allowedChannels: NotificationChannel::cases(), description: 'Social: social', isCrisisFloor: false));
    }
}
