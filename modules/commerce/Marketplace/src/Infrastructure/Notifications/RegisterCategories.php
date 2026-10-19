<?php

declare(strict_types=1);

namespace Marketplace\Infrastructure\Notifications;

use Marketplace\Application\Ports\Notifications\CategoryDefinition;
use Marketplace\Application\Ports\Notifications\CategoryKey;
use Marketplace\Application\Ports\Notifications\CategoryRegistrar;
use Marketplace\Application\Ports\Notifications\CategoryRegistry;
use Marketplace\Application\Ports\Notifications\NotificationChannel;

final readonly class RegisterCategories implements CategoryRegistrar
{
    public function register(CategoryRegistry $registry): void
    {
        $registry->register(definition: new CategoryDefinition(key: new CategoryKey('marketplace'), allowedChannels: [NotificationChannel::InApp], description: 'Marketplace: marketplace', isCrisisFloor: false));
    }
}
