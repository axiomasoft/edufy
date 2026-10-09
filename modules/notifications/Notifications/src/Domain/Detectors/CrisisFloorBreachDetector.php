<?php

declare(strict_types=1);

namespace Notifications\Domain\Detectors;

use LogicException;
use Notifications\Contracts\NotificationChannel;
use Notifications\Domain\Models\NotificationCategoryRecord;
use Notifications\Domain\Models\NotificationPreference;

final readonly class CrisisFloorBreachDetector
{
    /** @return list<string> preference IDs */
    public function preferenceIds(): array
    {
        $ids = [];
        foreach (NotificationPreference::query()
            ->whereIn('category', NotificationCategoryRecord::query()->where('is_crisis_floor', true)->select('key'))
            ->where('channel', NotificationChannel::InApp->value)
            ->where('is_enabled', false)
            ->orderBy('id')
            ->pluck('id')
            ->all() as $value) {
            if (! is_string($value)) {
                throw new LogicException('Expected string identifier.');
            }
            $ids[] = $value;
        }

        return $ids;
    }
}
