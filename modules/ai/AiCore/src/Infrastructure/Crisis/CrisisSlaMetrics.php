<?php

declare(strict_types=1);

namespace AiCore\Infrastructure\Crisis;

use AiCore\Application\Ports\Platform\SettingsPort;
use AiCore\Domain\Models\AiCrisisEvent;
use AiCore\Infrastructure\Composition\OwnerAdmission;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Log;

final readonly class CrisisSlaMetrics
{
    public function __construct(private SettingsPort|false|null $settings = null) {}

    public function slaMinutes(string $schoolId): int
    {
        OwnerAdmission::require('ai.infrastructure.crisis.crisisslametrics.slaMinutes');
        $value = OwnerAdmission::resolve($this->settings, SettingsPort::class)->resolve(key: 'ai.crisis_escalation_sla_minutes', scopeIds: ['school' => $schoolId]);

        return is_int($value) && $value > 0 ? $value : 5;
    }

    public function snapshot(AiCrisisEvent $event, ?string $schoolId): void
    {
        $event->setAttribute('sla_seconds', 60 * ($schoolId === null ? 5 : $this->slaMinutes($schoolId)));
    }

    private function elapsedSeconds(AiCrisisEvent $event): ?float
    {
        if ($event->getAttribute('receipt_received_at') === null || $event->notification_receipt_event_id === null) {
            return null;
        }

        return $event->detected_at->diffInSeconds(CarbonImmutable::parse($event->getAttribute('receipt_received_at')), false);
    }

    public function elapsedMinutes(AiCrisisEvent $event): ?float
    {
        $seconds = $this->elapsedSeconds($event);

        return $seconds === null ? null : $seconds / 60;
    }

    public function isBreached(AiCrisisEvent $event, string $schoolId): bool
    {
        $seconds = $this->elapsedSeconds($event);

        return $seconds === null || $seconds < 0 || $seconds > $event->getAttribute('sla_seconds');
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
            'sla_seconds' => $event->getAttribute('sla_seconds'),
            'clock_anomaly' => $event->getAttribute('clock_anomaly'),
        ]);
    }
}
