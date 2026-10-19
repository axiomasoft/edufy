<?php

declare(strict_types=1);

namespace Messenger\Infrastructure\Notifications;

use Messenger\Application\Ports\Notifications\CategoryDefinition;
use Messenger\Application\Ports\Notifications\CategoryKey;
use Messenger\Application\Ports\Notifications\CategoryRegistrar;
use Messenger\Application\Ports\Notifications\CategoryRegistry;
use Messenger\Application\Ports\Notifications\NotificationChannel;

final readonly class RegisterCategories implements CategoryRegistrar
{
    public function register(CategoryRegistry $registry): void
    {
        $registry->register(definition: new CategoryDefinition(key: new CategoryKey('messages'), allowedChannels: NotificationChannel::cases(), description: 'Messenger: messages', isCrisisFloor: false));
    }
}
