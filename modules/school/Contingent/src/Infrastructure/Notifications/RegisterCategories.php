<?php

declare(strict_types=1);

namespace Contingent\Infrastructure\Notifications;

use Notifications\Contracts\CategoryDefinition;
use Notifications\Contracts\CategoryKey;
use Notifications\Contracts\CategoryRegistrar;
use Notifications\Contracts\CategoryRegistry;
use Notifications\Contracts\NotificationChannel;

final readonly class RegisterCategories implements CategoryRegistrar
{
    public function register(CategoryRegistry $registry): void
    {
        $registry->register(definition: new CategoryDefinition(key: new CategoryKey('enrollment'), allowedChannels: NotificationChannel::cases(), description: 'Contingent: enrollment', isCrisisFloor: false));
        $registry->register(definition: new CategoryDefinition(key: new CategoryKey('contingent_schedule'), allowedChannels: [NotificationChannel::InApp], description: 'Contingent: contingent_schedule', isCrisisFloor: false));
        $registry->register(definition: new CategoryDefinition(key: new CategoryKey('contingent_vetting'), allowedChannels: [NotificationChannel::InApp], description: 'Contingent: contingent_vetting', isCrisisFloor: false));
    }
}
