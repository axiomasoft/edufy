<?php

declare(strict_types=1);

namespace Clubs\Infrastructure\Notifications;

use Clubs\Infrastructure\Composition\AcademyAdmission;
use Notifications\Contracts\CategoryDefinition;
use Notifications\Contracts\CategoryKey;
use Notifications\Contracts\CategoryRegistrar;
use Notifications\Contracts\CategoryRegistry;
use Notifications\Contracts\NotificationChannel;

final readonly class RegisterCategories implements CategoryRegistrar
{
    public function register(CategoryRegistry $registry): void
    {
        AcademyAdmission::require('academy.events.notifications_category');
        $registry->register(definition: new CategoryDefinition(key: new CategoryKey('clubs'), allowedChannels: [NotificationChannel::InApp], description: 'Clubs: clubs', isCrisisFloor: false));
    }
}
