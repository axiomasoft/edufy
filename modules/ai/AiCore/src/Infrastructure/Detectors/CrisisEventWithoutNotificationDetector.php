<?php

declare(strict_types=1);

namespace AiCore\Infrastructure\Detectors;

use AiCore\Infrastructure\Composition\OwnerAdmission;
use Edufy\Kernel\Support\ModelSnapshot;
use Illuminate\Support\Facades\DB;

final readonly class CrisisEventWithoutNotificationDetector
{
    /** @return list<string> */
    public function eventIds(): array
    {
        OwnerAdmission::require('ai.infrastructure.detectors.crisiseventwithoutnotificationdetector.eventIds');

        return ModelSnapshot::stringList(DB::table('ai_crisis_events')
            ->whereNull('notification_receipt_event_id')
            ->orderBy('id')->pluck('id')->all());
    }
}
