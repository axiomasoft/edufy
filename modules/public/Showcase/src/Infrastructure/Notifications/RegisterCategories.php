<?php

declare(strict_types=1);

namespace Showcase\Infrastructure\Notifications;

use Showcase\Application\Ports\Notifications\CategoryDefinition;
use Showcase\Application\Ports\Notifications\CategoryKey;
use Showcase\Application\Ports\Notifications\CategoryRegistrar;
use Showcase\Application\Ports\Notifications\CategoryRegistry;
use Showcase\Application\Ports\Notifications\NotificationChannel;

final readonly class RegisterCategories implements CategoryRegistrar
{
    public function register(CategoryRegistry $registry): void
    {
        $registry->register(definition: new CategoryDefinition(key: new CategoryKey('showcase'), allowedChannels: [NotificationChannel::InApp], description: 'Showcase: showcase', isCrisisFloor: false));
    }
}
