<?php

declare(strict_types=1);

namespace Government\Infrastructure\Notifications;

use Government\Application\Ports\Notifications\CategoryDefinition;
use Government\Application\Ports\Notifications\CategoryKey;
use Government\Application\Ports\Notifications\CategoryRegistrar;
use Government\Application\Ports\Notifications\CategoryRegistry;
use Government\Application\Ports\Notifications\NotificationChannel;

final readonly class RegisterCategories implements CategoryRegistrar
{
    public function register(CategoryRegistry $registry): void
    {
        $registry->register(definition: new CategoryDefinition(key: new CategoryKey('government'), allowedChannels: [NotificationChannel::InApp], description: 'Government: government', isCrisisFloor: false));
    }
}
