<?php

declare(strict_types=1);

namespace SchoolOrg\Infrastructure\Messaging;

use DateTimeImmutable;
use Edufy\Kernel\Events\EventEnvelopeData;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Outbox\InboxDeduplicator;
use Illuminate\Support\Str;
use LogicException;
use SchoolOrg\Application\Government\ApplyJurisdictionChanged;

/**
 * Prepared for authenticated Government delivery; parent integration owns subscription after U2 review.
 * The delivery boundary installs the school context. Inbox and projection commit on the same connection.
 * The displayed ministry remains a projection, never an authorization source.
 */
final readonly class JurisdictionChangedConsumer
{
    public const string NAME = 'gov.school.jurisdiction_changed';

    public const string CONSUMER_KEY = 'school.jurisdiction_projection';

    public function __construct(
        private InboxDeduplicator $inbox,
        private ApplyJurisdictionChanged $projection,
        private TenantContext $tenant,
    ) {}

    public function handle(EventEnvelopeData $event): string
    {
        if ($event->name !== self::NAME || $event->schemaVersion !== 1) {
            return 'ignored';
        }
        $payload = $event->payload;
        $fields = ['school_id', 'ministry_id', 'history_id', 'revision', 'valid_from'];
        if (array_diff($fields, array_keys($payload)) !== [] || array_diff(array_keys($payload), $fields) !== []
            || $event->schoolId === null || $payload['school_id'] !== $event->schoolId
            || ! is_int($payload['revision']) || $payload['revision'] < 1) {
            throw new LogicException('Invalid Government jurisdiction facts or school scope.');
        }
        foreach ([$event->eventId, $payload['school_id'], $payload['ministry_id'], $payload['history_id']] as $id) {
            if (! is_string($id) || ! Str::isUuid($id)) {
                throw new LogicException('Government jurisdiction IDs must be UUIDs.');
            }
        }
        $date = is_string($payload['valid_from']) && preg_match('/^\d{4}-\d{2}-\d{2}$/D', $payload['valid_from']) === 1
            ? DateTimeImmutable::createFromFormat('!Y-m-d', $payload['valid_from']) : false;
        if ($date === false || $date->format('Y-m-d') !== $payload['valid_from']) {
            throw new LogicException('Invalid Government jurisdiction effective date.');
        }
        $this->tenant->assertKey(new TenantKey('school', $event->schoolId));

        $outcome = 'duplicate';
        $this->inbox->process($event, self::CONSUMER_KEY, function () use ($payload, &$outcome): void {
            $outcome = $this->projection->handle($payload) ? 'applied' : 'stale';
        });

        return $outcome;
    }
}
