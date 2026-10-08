<?php

declare(strict_types=1);

namespace AiCore\Infrastructure\Notifications;

use Notifications\Contracts\CategoryDefinition;
use Notifications\Contracts\CategoryKey;
use Notifications\Contracts\CategoryRegistrar;
use Notifications\Contracts\CategoryRegistry;
use Notifications\Contracts\NotificationChannel;

final readonly class RegisterCategories implements CategoryRegistrar
{
    public function register(CategoryRegistry $registry): void
    {
        $registry->register(definition: new CategoryDefinition(key: new CategoryKey('ai_summaries'), allowedChannels: NotificationChannel::cases(), description: 'AiCore: ai_summaries', isCrisisFloor: false));
        $registry->register(definition: new CategoryDefinition(key: new CategoryKey('crisis'), allowedChannels: NotificationChannel::cases(), description: 'AiCore: crisis', isCrisisFloor: true));
        $registry->register(definition: new CategoryDefinition(key: new CategoryKey('aicore_billing'), allowedChannels: [NotificationChannel::InApp], description: 'AiCore: aicore_billing', isCrisisFloor: false));
    }
}
