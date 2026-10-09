<?php

declare(strict_types=1);

namespace AiCore\Infrastructure\Crisis;

use AiCore\Contracts\CrisisReportData;
use AiCore\Contracts\CrisisReporter;
use AiCore\Domain\Events\CrisisDetected;
use AiCore\Domain\Models\AiCrisisEvent;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Edufy\Kernel\Events\EventBus;
use Edufy\Kernel\Events\EventRegistry;
use Edufy\Kernel\Tenancy\TenantContext;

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
        \AiCore\Infrastructure\Composition\OwnerAdmission::require('ai.infrastructure.crisis.crisisreporterimpl.report');
        $this->tenant->assertSchool($data->schoolId);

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

            \AiCore\Infrastructure\Composition\OwnerAdmission::resolve($this->events, \Edufy\Kernel\Events\EventBus::class)->publish(new CrisisDetected(
                tenant: $this->tenant,
                registry: \AiCore\Infrastructure\Composition\OwnerAdmission::resolve($this->registry, \Edufy\Kernel\Events\EventRegistry::class),
                payload: [
                    'crisis_event_id' => (string) $event->id,
                    'student_id' => $data->studentId,
                ],
            ));

            $event->update(['parent_notified_at' => now()]);
            \AiCore\Infrastructure\Composition\OwnerAdmission::resolve($this->sla, \AiCore\Infrastructure\Crisis\CrisisSlaMetrics::class)->alertIfBreached(event: $event->refresh(), schoolId: $data->schoolId);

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
