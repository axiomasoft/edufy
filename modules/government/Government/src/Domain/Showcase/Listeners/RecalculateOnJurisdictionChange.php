<?php

declare(strict_types=1);

namespace Government\Domain\Showcase\Listeners;

use DateTimeImmutable;
use Edufy\Kernel\Events\EventEnvelopeData;
use Government\Domain\Showcase\Jobs\RebuildMinistryStatsDailyJob;
use Government\Infrastructure\Composition\GovernmentAdmission;
use LogicException;

final readonly class RecalculateOnJurisdictionChange
{
    public function __construct(private RebuildMinistryStatsDailyJob|\Closure|null $job = null)
    {
        GovernmentAdmission::require('government.school.daily_projection');
    }

    public function handle(EventEnvelopeData $event): void
    {
        GovernmentAdmission::require('government.school.daily_projection');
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
