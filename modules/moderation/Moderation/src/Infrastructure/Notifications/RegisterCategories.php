<?php

declare(strict_types=1);

namespace Moderation\Infrastructure\Notifications;

use Moderation\Application\Ports\Notifications\CategoryDefinition;
use Moderation\Application\Ports\Notifications\CategoryKey;
use Moderation\Application\Ports\Notifications\CategoryRegistrar;
use Moderation\Application\Ports\Notifications\CategoryRegistry;
use Moderation\Application\Ports\Notifications\NotificationChannel;

final readonly class RegisterCategories implements CategoryRegistrar
{
    public function register(CategoryRegistry $registry): void
    {
        $registry->register(definition: new CategoryDefinition(key: new CategoryKey('moderation'), allowedChannels: NotificationChannel::cases(), description: 'Moderation: moderation', isCrisisFloor: false));
    }
}
