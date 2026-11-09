<?php

declare(strict_types=1);

namespace AiCore\Infrastructure\Crisis;

use AiCore\Contracts\CrisisReportData;
use AiCore\Contracts\CrisisReporter;
use AiCore\Domain\Events\CrisisDetected;
use AiCore\Domain\Models\AiCrisisEvent;
use AiCore\Infrastructure\Composition\OwnerAdmission;
use Edufy\Kernel\Events\EventBus;
use Edufy\Kernel\Events\EventRegistry;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final readonly class CrisisReporterImpl implements CrisisReporter
{
    private const MAX_TRANSCRIPT_CHARS = 500;

    public function __construct(
        private TenantContext $tenant,
        private EventBus|false|null $events = null,
        private EventRegistry|false|null $registry = null,
        private CrisisSlaMetrics|false|null $sla = null,
    ) {}

    public function report(CrisisReportData $data): string
    {
        OwnerAdmission::require('ai.infrastructure.crisis.crisisreporterimpl.report');
        TenantKey::assertColumn($this->tenant, $data->schoolId);

        return DB::transaction(function () use ($data): string {
            $detectedAt = now();
            $event = AiCrisisEvent::query()->create([
                'id' => (string) Str::uuid7(),
                'student_id' => $data->studentId,
                'detected_at' => $detectedAt,
                'trigger_source' => $data->triggerSource,
                'category' => $data->category,
                'confidence' => $data->confidence,
                'transcript_fragment' => $this->minimizeTranscript(fragment: $data->transcriptFragment),
                'action_taken' => $data->actionTaken,
                'source_type' => $data->sourceType,
                'source_id' => $data->sourceId,
                'source_ref' => $data->sourceRef,
                'ai_task_id' => $data->aiTaskId,
                'ai_session_id' => $data->aiSessionId,
            ]);

            $signal = new CrisisDetected(
                tenant: $this->tenant,
                registry: OwnerAdmission::resolve($this->registry, EventRegistry::class),
                payload: [
                    'crisis_event_id' => (string) $event->id,
                    'student_id' => $data->studentId,
                ],
            );
            $event->update(['notification_school_id' => $data->schoolId, 'notification_source_event_id' => $signal->eventId]);
            OwnerAdmission::resolve($this->events, EventBus::class)->publish($signal);

            // The local outbox proves durable enqueue only. A Notifications owner receipt must confirm delivery.
            OwnerAdmission::resolve($this->sla, CrisisSlaMetrics::class)->alertIfBreached(event: $event->refresh(), schoolId: $data->schoolId);

            return (string) $event->id;
        });
    }

    private function minimizeTranscript(?string $fragment): ?string
    {
        if ($fragment === null || $fragment === '') {
            return null;
        }

        return mb_strlen($fragment) > self::MAX_TRANSCRIPT_CHARS
            ? mb_substr($fragment, 0, self::MAX_TRANSCRIPT_CHARS)
            : $fragment;
    }
}
