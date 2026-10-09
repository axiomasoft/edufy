<?php

declare(strict_types=1);

namespace AiCore\Infrastructure\Crisis;

use AiCore\Domain\Models\AiCrisisEvent;
use Illuminate\Support\Facades\Log;
use AiCore\Application\Ports\Platform\SettingsPort;

final readonly class CrisisSlaMetrics
{
    public function __construct(private SettingsPort|false|null $settings = null) {}

    public function slaMinutes(string $schoolId): int
    {
        \AiCore\Infrastructure\Composition\OwnerAdmission::require('ai.infrastructure.crisis.crisisslametrics.slaMinutes');
        $value = \AiCore\Infrastructure\Composition\OwnerAdmission::resolve($this->settings, \AiCore\Application\Ports\Platform\SettingsPort::class)->resolve(key: 'ai.crisis_escalation_sla_minutes', scopeIds: ['school' => $schoolId]);

        return is_int($value) ? $value : 5;
    }

    public function elapsedMinutes(AiCrisisEvent $event): ?float
    {
        if ($event->parent_notified_at === null) {
            return null;
        }

        return $event->detected_at->diffInSeconds($event->parent_notified_at) / 60;
    }

    public function isBreached(AiCrisisEvent $event, string $schoolId): bool
    {
        $elapsed = $this->elapsedMinutes(event: $event);
        if ($elapsed === null) {
            return true;
        }

        return $elapsed > $this->slaMinutes(schoolId: $schoolId);
    }

    public function alertIfBreached(AiCrisisEvent $event, string $schoolId): void
    {
        if (! $this->isBreached(event: $event, schoolId: $schoolId)) {
            return;
        }

        Log::warning('aicore.crisis.sla_breached', [
            'crisis_event_id' => $event->id,
            'student_id' => $event->student_id,
            'school_id' => $schoolId,
            'elapsed_minutes' => $this->elapsedMinutes(event: $event),
            'sla_minutes' => $this->slaMinutes(schoolId: $schoolId),
        ]);
    }
}
