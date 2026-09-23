<?php

declare(strict_types=1);

namespace Government\Domain\Showcase\Listeners;

use DateTimeImmutable;
use Government\Domain\Showcase\Jobs\RebuildMinistryStatsDailyJob;
use LogicException;
use Platform\Contracts\EventEnvelopeData;

final readonly class RecalculateOnJurisdictionChange
{
    public function __construct(private RebuildMinistryStatsDailyJob $job) {}

    public function handle(EventEnvelopeData $event): void
    {
        if ($event->name !== 'gov.school.jurisdiction_changed' || $event->schemaVersion !== 1) {
            throw new LogicException('Unexpected jurisdiction event: '.$event->name);
        }

        $schoolId = $event->payload['school_id'] ?? null;
        if (! is_string($schoolId)) {
            throw new LogicException('Jurisdiction event requires school_id.');
        }

        $today = new DateTimeImmutable('today');
        $from = $today->modify('-30 days');

        $this->job->recalculateSchool(schoolId: $schoolId, from: $from, to: $today);
    }
}
