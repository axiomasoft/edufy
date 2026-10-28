<?php

declare(strict_types=1);

namespace Contingent\Infrastructure\Messaging;

use Contingent\Contracts\PlatformBanStaffMembership;
use Contingent\Domain\Models\SanctionProjectionRecord;
use Contingent\Domain\Models\StaffSanction;
use Contingent\Infrastructure\Moderation\SanctionProjectionCoverage;
use Edufy\Kernel\Events\EventEnvelopeData;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Outbox\InboxDeduplicator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;

/**
 * Prepared U6 consumer; the production entry point is the guarded SanctionEventsSubscription.
 * The delivery boundary must authenticate Moderation and install the envelope's tenant context.
 * Inbox, owner revision and membership effect use the same default-connection transaction.
 * Restoration follows Moderation's existing kind-specific policy, with proven local provenance.
 * Without verified projection completeness terminal delivery throws and rolls back, including its inbox claim.
 */
final readonly class SanctionEventsConsumer
{
    public const string CONSUMER_KEY = 'contingent.staff_sanctions';

    public const array VERSIONS = [
        'moderation.sanction.issued' => 2,
        'moderation.appeal.resolved' => 2,
        'moderation.sanction.revoked' => 1,
        'moderation.sanction.expired' => 1,
    ];

    public function __construct(
        private InboxDeduplicator $inbox,
        private PlatformBanStaffMembership $memberships,
        private TenantContext $tenant,
    ) {}

    public function handle(EventEnvelopeData $event): string
    {
        // In particular, prescreen verdict.revoked and the legacy v1 facts cannot restore staff.
        if ((self::VERSIONS[$event->name] ?? null) !== $event->schemaVersion) {
            return 'ignored';
        }
        $facts = $this->facts($event);
        if (! in_array($facts['kind'], ['platform_ban', 'teaching_suspension'], true)) {
            return 'ignored';
        }

        return DB::transaction(function () use ($event, $facts): string {
            SanctionProjectionCoverage::lock();

            return $this->deliver($event, $facts);
        });
    }

    private function deliver(EventEnvelopeData $event, array $facts): string
    {
        $result = 'duplicate';
        $processed = $this->inbox->process(event: $event, consumerKey: self::CONSUMER_KEY, handler: function () use ($facts, &$result): void {
            $result = $this->apply($facts);
        });
        if (! $processed) {
            // Repair the previous implementation's acknowledged pending terminals on explicit redelivery too.
            // Settled duplicates remain inert; this does not infer any missing authoritative grounds.
            $result = DB::transaction(function () use ($facts): string {
                $this->lockUser($facts['user_id']);
                $sanction = StaffSanction::query()->whereKey($facts['sanction_id'])->lockForUpdate()->first();
                if (! $sanction?->restoration_pending || $sanction->sanction_revision !== $facts['sanction_revision']
                    || $sanction->sanction_status !== $facts['sanction_status']) {
                    return 'duplicate';
                }

                return $this->apply($facts);
            });
        }

        return $result;
    }

    /** Apply a retained owner fact without inventing an event or an inbox claim. */
    public function reconcile(SanctionProjectionRecord $record): string
    {
        $this->tenant->assertKey(new TenantKey($record->school_id === null ? 'platform' : 'school', $record->school_id));

        return DB::transaction(function () use ($record): string {
            SanctionProjectionCoverage::lock();
            $facts = ['sanction_id' => $record->id, 'user_id' => $record->user_id, 'school_id' => $record->school_id,
                'kind' => $record->kind, 'sanction_status' => $record->sanction_status, 'sanction_revision' => $record->sanction_revision];
            $sanction = new StaffSanction(array_diff_key($facts, ['sanction_id' => true]));
            $sanction->id = $record->id;
            (new SanctionProjectionCoverage)->assertRestorable($sanction, $record->deleted);

            return $this->apply($facts, $record->deleted);
        });
    }

    /** @param array{sanction_id: string, user_id: string, school_id: ?string, kind: string, sanction_status: string, sanction_revision: int} $facts */
    private function apply(array $facts, bool $deleted = false): string
    {
        // Different grounds for one user must serialize across school/platform deliveries too.
        $this->lockUser($facts['user_id']);
        $owner = SanctionProjectionRecord::query()->find($facts['sanction_id']);
        if ($owner !== null) {
            if ($owner->user_id !== $facts['user_id'] || $owner->school_id !== $facts['school_id'] || $owner->kind !== $facts['kind']) {
                throw new LogicException('Sanction identity or tenant changed.');
            }
            if ($owner->sanction_revision > $facts['sanction_revision']) {
                return 'stale';
            }
            if ($owner->sanction_revision === $facts['sanction_revision'] && ($owner->deleted !== $deleted || $owner->sanction_status !== $facts['sanction_status'])) {
                throw new LogicException('Conflicting facts for the same sanction revision.');
            }
        }
        $values = [
            'id' => $facts['sanction_id'], 'user_id' => $facts['user_id'], 'school_id' => $facts['school_id'],
            'kind' => $facts['kind'], 'sanction_status' => $facts['sanction_status'],
            'deleted' => $deleted,
            'sanction_revision' => $facts['sanction_revision'], 'restoration_pending' => $deleted || $facts['sanction_status'] !== 'active',
            'created_at' => now(), 'updated_at' => now(),
        ];
        // Unique owner ID serializes first delivery too; the subsequent row lock serializes revisions.
        $inserted = StaffSanction::query()->insertOrIgnore($values);
        $sanction = StaffSanction::query()->whereKey($facts['sanction_id'])->lockForUpdate()->first();
        if ($sanction === null || $sanction->school_id !== $facts['school_id']
            || $sanction->user_id !== $facts['user_id'] || $sanction->kind !== $facts['kind']) {
            throw new LogicException('Sanction identity or tenant changed.');
        }
        if ($inserted === 0) {
            if ($facts['sanction_revision'] < $sanction->sanction_revision) {
                return 'stale';
            }
            if ($facts['sanction_revision'] === $sanction->sanction_revision) {
                if ($facts['sanction_status'] !== $sanction->sanction_status || $sanction->deleted !== $deleted) {
                    throw new LogicException('Conflicting facts for the same sanction revision.');
                }
                if ($sanction->restoration_pending) {
                    return $this->restore($sanction, $deleted);
                }

                // Appeal and direct revoke can legitimately carry the same owner revision.
                return 'unchanged';
            }
            $sanction->update([
                'sanction_status' => $facts['sanction_status'], 'sanction_revision' => $facts['sanction_revision'],
                'deleted' => $deleted,
                'restoration_pending' => $deleted || $facts['sanction_status'] !== 'active',
            ]);
        }
        if ($deleted || $facts['sanction_status'] !== 'active') {
            return $this->restore($sanction, $deleted);
        }
        if ($facts['kind'] === 'platform_ban') {
            $this->memberships->deactivateAllForUser($facts['user_id']);
        } else {
            $this->memberships->deactivateForSchool(userId: $facts['user_id'], schoolId: $facts['school_id']);
        }

        return 'deactivated';
    }

    private function lockUser(string $userId): void
    {
        DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', [self::CONSUMER_KEY.':'.$userId]);
    }

    private function restore(StaffSanction $sanction, bool $deleted = false): string
    {
        $coverage = new SanctionProjectionCoverage;
        $snapshots = $coverage->assertRestorable($sanction, $deleted);
        // Same predicate as SanctionsProcessHandler::restoreMembershipIfAllowed:
        // platform release ignores teaching suspensions; school release sees platform + own school.
        $blocked = $coverage->blocked($sanction, $snapshots);
        $restored = $blocked ? 0 : ($sanction->kind === 'platform_ban'
            ? $this->memberships->restoreAllForUser($sanction->user_id)
            : $this->memberships->restoreForSchool(userId: $sanction->user_id, schoolId: $sanction->school_id));
        $sanction->update(['restoration_pending' => false]);

        return $blocked ? 'restoration_blocked' : ($restored > 0 ? 'restored' : 'restoration_not_owned');
    }

    /** @return array{sanction_id: string, user_id: string, school_id: ?string, kind: string, sanction_status: string, sanction_revision: int} */
    private function facts(EventEnvelopeData $event): array
    {
        $payload = $event->payload;
        $appeal = $event->name === 'moderation.appeal.resolved';
        $fields = ['sanction_id', 'user_id', 'school_id', 'scope', 'kind', 'sanction_status', 'sanction_revision'];
        if ($appeal) {
            $fields = [...$fields, 'appeal_id', 'status'];
        }
        if (array_diff($fields, array_keys($payload)) !== [] || array_diff(array_keys($payload), $fields) !== []) {
            throw new LogicException('Incomplete or unknown owner sanction facts.');
        }
        foreach ([$event->eventId, $payload['sanction_id'], $payload['user_id'], ...($appeal ? [$payload['appeal_id']] : [])] as $id) {
            if (! is_string($id) || ! Str::isUuid($id)) {
                throw new LogicException('Sanction event IDs must be UUIDs.');
            }
        }
        $school = $payload['school_id'];
        if (($payload['scope'] === 'platform' && $school !== null)
            || ($payload['scope'] === 'school' && (! is_string($school) || ! Str::isUuid($school)))
            || ! in_array($payload['scope'], ['school', 'platform'], true)
            || $event->schoolId !== $school) {
            throw new LogicException('Sanction envelope and owner scope disagree.');
        }
        $this->tenant->assertKey(new TenantKey(type: $payload['scope'], id: $school));
        if (! in_array($payload['kind'], ['mute', 'post_ban', 'messaging_ban', 'community_ban', 'platform_ban', 'warning', 'teaching_suspension'], true)
            || ($payload['kind'] === 'platform_ban' && $school !== null)
            || ($payload['kind'] === 'teaching_suspension' && $school === null)
            || ! is_int($payload['sanction_revision']) || $payload['sanction_revision'] < 1) {
            throw new LogicException('Invalid sanction kind, scope or persisted revision.');
        }
        $statuses = match ($event->name) {
            'moderation.sanction.issued' => ['active'],
            'moderation.sanction.revoked' => ['revoked'],
            'moderation.sanction.expired' => ['expired'],
            default => ['active', 'revoked', 'expired'],
        };
        if (! in_array($payload['sanction_status'], $statuses, true)
            || ($appeal && (! in_array($payload['status'], ['upheld', 'overturned'], true)
                || ($payload['status'] === 'overturned' && $payload['sanction_status'] !== 'revoked')))) {
            throw new LogicException('Event outcome disagrees with persisted sanction status.');
        }

        return array_intersect_key($payload, array_flip(['sanction_id', 'user_id', 'school_id', 'kind', 'sanction_status', 'sanction_revision']));
    }
}
