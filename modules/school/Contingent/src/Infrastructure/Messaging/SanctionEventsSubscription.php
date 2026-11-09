<?php

declare(strict_types=1);

namespace Contingent\Infrastructure\Messaging;

use Contingent\Domain\Models\SanctionProjectionRecord;
use Contingent\Domain\Models\StaffSanction;
use Contingent\Infrastructure\Moderation\SanctionProjectionCoverage;
use Edufy\Kernel\Events\EventEnvelopeData;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Runtime\ServiceCatalog;
use Illuminate\Support\Facades\DB;
use LogicException;

/** Authenticated SQL relay entry point. Preparation never grants production admission. */
final readonly class SanctionEventsSubscription
{
    public const string CAPABILITY = 'school.contingent.sanction_events';

    public function __construct(private SanctionEventsConsumer $consumer) {}

    public static function assertAvailable(): void
    {
        if (config('contingent.sanction_events_enabled') !== true) {
            throw new CapabilityUnavailable(self::CAPABILITY, 'school', 'sanction_events_disabled');
        }
        // Only the isolated testing environment may exercise explicit opt-in before production ACCEPT.
        if (! app()->environment('testing')) {
            ServiceCatalog::requireCapability(self::CAPABILITY, 'school');
        }
    }

    public function handle(EventEnvelopeData $event): string
    {
        self::assertAvailable();
        if ((SanctionEventsConsumer::VERSIONS[$event->name] ?? null) !== $event->schemaVersion) {
            throw new LogicException('Event/version is not a Contingent sanction subscription.');
        }
        if (! in_array($event->payload['kind'] ?? null, ['platform_ban', 'teaching_suspension'], true)) {
            return $this->consumer->handle($event);
        }

        return DB::transaction(function () use ($event): string {
            SanctionProjectionCoverage::lock();
            // Issued facts also need authority: a flag, empty outbox or school-only bootstrap is insufficient.
            // Reuse the same exact epoch/generation/fence/owner-revision proof as restoration, without saving a row.
            $facts = new StaffSanction(array_intersect_key($event->payload, array_flip([
                'user_id', 'school_id', 'kind', 'sanction_status', 'sanction_revision',
            ])));
            $facts->id = $event->payload['sanction_id'] ?? null;
            $owner = SanctionProjectionRecord::query()->find($facts->id);
            $deleted = false;
            if ($owner !== null && $owner->sanction_revision > $facts->sanction_revision) {
                // Catch-up can precede old deliveries. Verify current coverage, then let the consumer
                // acknowledge the older fact as stale; otherwise an old issue would strand its terminal.
                $facts->sanction_revision = $owner->sanction_revision;
                $facts->sanction_status = $owner->sanction_status;
                $deleted = $owner->deleted;
            }
            (new SanctionProjectionCoverage)->assertRestorable($facts, $deleted);

            return $this->consumer->handle($event);
        });
    }
}
