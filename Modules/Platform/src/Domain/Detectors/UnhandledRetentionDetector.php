<?php

declare(strict_types=1);

namespace Platform\Domain\Detectors;

use Carbon\CarbonImmutable;
use Notifications\Domain\Models\Notification;
use Platform\Contracts\DataLifecycleRegistry;

final readonly class UnhandledRetentionDetector
{
    public function __construct(private DataLifecycleRegistry $registry) {}

    /** @return list<string> notification IDs outside their window when no policy is registered */
    public function notificationIdsOlderThan(CarbonImmutable $before): array
    {
        try {
            $this->registry->policyFor(model: Notification::class);

            return [];
        } catch (\LogicException) {
            return Notification::query()
                ->where('created_at', '<', $before)
                ->orderBy('created_at')
                ->orderBy('id')
                ->pluck('id')
                ->all();
        }
    }
}
