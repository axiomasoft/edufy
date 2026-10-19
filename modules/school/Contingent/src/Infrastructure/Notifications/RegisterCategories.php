<?php

declare(strict_types=1);

namespace Contingent\Infrastructure\Notifications;

use Contingent\Application\Ports\Notifications\CategoryDefinition;
use Contingent\Application\Ports\Notifications\CategoryKey;
use Contingent\Application\Ports\Notifications\CategoryRegistrar;
use Contingent\Application\Ports\Notifications\CategoryRegistry;
use Contingent\Application\Ports\Notifications\NotificationChannel;

final readonly class RegisterCategories implements CategoryRegistrar
{
    public function register(CategoryRegistry $registry): void
    {
        $registry->register(definition: new CategoryDefinition(key: new CategoryKey('enrollment'), allowedChannels: NotificationChannel::cases(), description: 'Contingent: enrollment', isCrisisFloor: false));
        $registry->register(definition: new CategoryDefinition(key: new CategoryKey('contingent_schedule'), allowedChannels: [NotificationChannel::InApp], description: 'Contingent: contingent_schedule', isCrisisFloor: false));
        $registry->register(definition: new CategoryDefinition(key: new CategoryKey('contingent_vetting'), allowedChannels: [NotificationChannel::InApp], description: 'Contingent: contingent_vetting', isCrisisFloor: false));
    }
}
