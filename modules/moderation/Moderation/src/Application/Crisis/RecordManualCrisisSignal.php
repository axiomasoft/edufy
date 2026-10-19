<?php

declare(strict_types=1);

namespace Moderation\Application\Crisis;

use Edufy\Kernel\Events\EventBus;
use Edufy\Kernel\Events\EventRegistry;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\ServiceCatalog;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;
use Moderation\Domain\Events\ModerationManualCrisisRequested;
use Moderation\Domain\Models\ManualCrisisSignal;
use Moderation\Domain\Models\Report;

/** One durable human-delivery request per accepted school/report; no AI or recipient IO. */
final readonly class RecordManualCrisisSignal
{
    public function __construct(private TenantContext $tenant, private EventBus $events, private EventRegistry $registry) {}

    public function execute(Report $report, string $trigger): void
    {
        ServiceCatalog::requireCapability('moderation.crisis.manual_signal.record', 'moderation');
        $school = $report->school_id;
        if (! is_string($school) || ! Str::isUuid($school) || ! Str::isUuid($report->id)
            || ! in_array($trigger, ['manual_report_danger', 'manual_moderator_crisis'], true)) {
            throw new LogicException('Manual crisis delivery requires an accepted school report.');
        }
        $this->tenant->runFor(new TenantKey('school', $school), fn () => DB::transaction(function () use ($school, $report, $trigger): void {
            if (! Report::query()->where('mod_reports.school_id', $school)->whereKey($report->id)->exists()) {
                throw new LogicException('Manual crisis source does not match its school.');
            }
            $created = ManualCrisisSignal::query()->where('mod_manual_crisis_signals.school_id', $school)->firstOrCreate([
                'school_id' => $school, 'report_id' => $report->id,
            ], ['trigger_source' => $trigger, 'created_at' => now()]);
            if (! $created->wasRecentlyCreated) {
                return;
            }
            $this->events->publish(new ModerationManualCrisisRequested(tenant: $this->tenant, registry: $this->registry,
                payload: ['report_id' => $report->id, 'trigger_source' => $trigger], actor: ['type' => 'system', 'id' => null]));
        }));
    }
}
