<?php

declare(strict_types=1);

namespace Notifications\Domain\Detectors;

use Notifications\Domain\Enums\NotificationCategory;
use Notifications\Domain\Enums\NotificationChannel;
use Notifications\Domain\Models\NotificationPreference;

final readonly class CrisisFloorBreachDetector
{
    /** @return list<string> preference IDs */
    public function preferenceIds(): array
    {
        return NotificationPreference::query()
            ->where('category', NotificationCategory::Crisis)
            ->where('channel', NotificationChannel::InApp)
            ->where('is_enabled', false)
            ->orderBy('id')
            ->pluck('id')
            ->all();
    }
}
