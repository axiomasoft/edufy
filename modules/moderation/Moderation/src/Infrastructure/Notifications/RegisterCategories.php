<?php

declare(strict_types=1);

namespace Moderation\Infrastructure\Notifications;

use Notifications\Contracts\CategoryDefinition;
use Notifications\Contracts\CategoryKey;
use Notifications\Contracts\CategoryRegistrar;
use Notifications\Contracts\CategoryRegistry;
use Notifications\Contracts\NotificationChannel;

final readonly class RegisterCategories implements CategoryRegistrar
{
    public function register(CategoryRegistry $registry): void
    {
        $registry->register(definition: new CategoryDefinition(key: new CategoryKey('moderation'), allowedChannels: NotificationChannel::cases(), description: 'Moderation: moderation', isCrisisFloor: false));
    }
}
