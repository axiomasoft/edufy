<?php

declare(strict_types=1);

namespace Government\Infrastructure\Messaging;

use Edufy\Kernel\Events\EventEnvelopeData;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Outbox\InboxDeduplicator;
use Government\Infrastructure\SchoolFacts\SchoolFactInputs;
use Illuminate\Support\Str;
use LogicException;

/** The integration transport authenticates School's runtime and installs the event's tenant before dispatch. */
final readonly class SchoolFactsConsumer
{
    public const string NAME = 'analytics.school_facts.published';

    public const string CONSUMER_KEY = 'government.school_fact_inputs';

    public function __construct(private InboxDeduplicator $inbox, private SchoolFactInputs $inputs, private TenantContext $tenant) {}

    public function handle(EventEnvelopeData $event): string
    {
        if ($event->name !== self::NAME || $event->schemaVersion !== 1) {
            return 'ignored';
        }
        if (! Str::isUuid($event->eventId) || $event->schoolId === null || ($event->payload['meta']['school_id'] ?? null) !== $event->schoolId) {
            throw new LogicException('School facts delivery has an invalid school or event ID.');
        }
        $this->tenant->assertKey(new TenantKey('school', $event->schoolId));
        $this->inputs->validate($event->payload);
        $outcome = 'duplicate';
        $this->inbox->process($event, self::CONSUMER_KEY, function () use ($event, &$outcome): void {
            $outcome = $this->inputs->remember($event->payload, $event->eventId);
        });

        return $outcome;
    }
}
