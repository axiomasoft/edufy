<?php

declare(strict_types=1);

namespace AiCore\Infrastructure\Detectors;

use Illuminate\Support\Facades\DB;
use Platform\Domain\Models\ModelSnapshot;

final readonly class CrisisEventWithoutNotificationDetector
{
    /** @return list<string> */
    public function eventIds(): array
    {
        \AiCore\Infrastructure\Composition\OwnerAdmission::require('ai.infrastructure.detectors.crisiseventwithoutnotificationdetector.eventIds');
        return ModelSnapshot::stringList(DB::table('ai_crisis_events')
            ->whereNull('parent_notified_at')
            ->orderBy('id')->pluck('id')->all());
    }
}
