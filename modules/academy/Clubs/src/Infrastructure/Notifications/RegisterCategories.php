<?php

declare(strict_types=1);

namespace Clubs\Infrastructure\Notifications;

use Clubs\Application\Ports\Notifications\CategoryDefinition;
use Clubs\Application\Ports\Notifications\CategoryKey;
use Clubs\Application\Ports\Notifications\CategoryRegistrar;
use Clubs\Application\Ports\Notifications\CategoryRegistry;
use Clubs\Application\Ports\Notifications\NotificationChannel;
use Clubs\Infrastructure\Composition\AcademyAdmission;

final readonly class RegisterCategories implements CategoryRegistrar
{
    public function register(CategoryRegistry $registry): void
    {
        AcademyAdmission::require('academy.events.notifications_category');
        $registry->register(definition: new CategoryDefinition(key: new CategoryKey('clubs'), allowedChannels: [NotificationChannel::InApp], description: 'Clubs: clubs', isCrisisFloor: false));
    }
}
