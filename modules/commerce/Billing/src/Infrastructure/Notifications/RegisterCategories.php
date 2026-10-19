<?php

declare(strict_types=1);

namespace Billing\Infrastructure\Notifications;

use Billing\Application\Ports\Notifications\CategoryDefinition;
use Billing\Application\Ports\Notifications\CategoryKey;
use Billing\Application\Ports\Notifications\CategoryRegistrar;
use Billing\Application\Ports\Notifications\CategoryRegistry;
use Billing\Application\Ports\Notifications\NotificationChannel;

final readonly class RegisterCategories implements CategoryRegistrar
{
    public function register(CategoryRegistry $registry): void
    {
        $registry->register(definition: new CategoryDefinition(key: new CategoryKey('billing'), allowedChannels: NotificationChannel::cases(), description: 'Billing: billing', isCrisisFloor: false));
    }
}
