<?php

declare(strict_types=1);

namespace Journal\Infrastructure\Notifications;

use Journal\Application\Ports\Notifications\CategoryDefinition;
use Journal\Application\Ports\Notifications\CategoryKey;
use Journal\Application\Ports\Notifications\CategoryRegistrar;
use Journal\Application\Ports\Notifications\CategoryRegistry;
use Journal\Application\Ports\Notifications\NotificationChannel;

final readonly class RegisterCategories implements CategoryRegistrar
{
    public function register(CategoryRegistry $registry): void
    {
        $registry->register(definition: new CategoryDefinition(key: new CategoryKey('grades'), allowedChannels: NotificationChannel::cases(), description: 'Journal: grades', isCrisisFloor: false));
        $registry->register(definition: new CategoryDefinition(key: new CategoryKey('homework'), allowedChannels: NotificationChannel::cases(), description: 'Journal: homework', isCrisisFloor: false));
        $registry->register(definition: new CategoryDefinition(key: new CategoryKey('attendance'), allowedChannels: NotificationChannel::cases(), description: 'Journal: attendance', isCrisisFloor: false));
        $registry->register(definition: new CategoryDefinition(key: new CategoryKey('behavior'), allowedChannels: NotificationChannel::cases(), description: 'Journal: behavior', isCrisisFloor: false));
        $registry->register(definition: new CategoryDefinition(key: new CategoryKey('schedule'), allowedChannels: NotificationChannel::cases(), description: 'Journal: schedule', isCrisisFloor: false));
    }
}
