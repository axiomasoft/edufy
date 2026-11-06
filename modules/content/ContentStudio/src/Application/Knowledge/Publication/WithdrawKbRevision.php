<?php

declare(strict_types=1);

namespace ContentStudio\Application\Knowledge\Publication;

use ContentStudio\Application\Content\Publication\WithdrawModuleRevision;
use ContentStudio\Application\Knowledge\KbReadAuthority;
use ContentStudio\Application\Ports\Knowledge\KbWithdrawalCache;
use ContentStudio\Domain\Content\Models\CntModulePrescreenRequest;
use ContentStudio\Domain\Knowledge\Enums\KbEntryStatus;
use ContentStudio\Domain\Knowledge\Models\KbEntry;
use ContentStudio\Domain\Knowledge\Models\KbPublicationBasis;
use ContentStudio\Domain\Knowledge\Models\KbRevisionWithdrawal;
use Edufy\Kernel\Audit\AuditPort;
use Edufy\Kernel\Audit\AuditRecord;
use Edufy\Kernel\Events\EventEnvelopeData;
use Edufy\Kernel\StateMachine\StateMachinePort;
use Edufy\Kernel\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;

/** Local SQL-only effect under Relay/FencedConsumer's authenticated publisher/scope/lease fence. */
final readonly class WithdrawKbRevision
{
    public const CONSUMER = 'content.kb_revision_withdrawal';

    public function __construct(
        private TenantContext $tenant,
        private AuditPort $audit,
        private StateMachinePort $machines,
        private WithdrawModuleRevision $modules,
        private KbWithdrawalCache $cache,
    ) {}

    public function handle(EventEnvelopeData $event): void
    {
        $payload = $event->payload;
        if (DB::transactionLevel() < 1 || $event->name !== 'moderation.verdict.revoked' || $event->schemaVersion !== 1
            || ! Str::isUuid($event->eventId) || $this->tenant->key()->storedId() !== $event->schoolId
            || array_diff(array_keys($payload), ['verdict_id', 'owner', 'object_revision', 'school_id']) !== []
            || ! is_string($payload['verdict_id'] ?? null) || ! Str::isUuid($payload['verdict_id'])
            || ! is_int($payload['object_revision'] ?? null) || $payload['object_revision'] < 0
            || ($payload['school_id'] ?? null) !== $event->schoolId
            || ! in_array($payload['owner'] ?? null, ['ai', 'commerce', 'community', 'content', 'files', 'government', 'identity', 'notifications', 'platform', 'public', 'school'], true)) {
            throw new LogicException('Invalid scoped KB withdrawal event.');
        }
        if ($payload['owner'] !== 'content') {
            $this->audit->write(new AuditRecord(action: 'kb_entry.withdrawal_ignored_other_owner', actorId: null,
                schoolId: $event->schoolId, objectType: 'moderation_verdict', objectId: $payload['verdict_id'],
                payload: ['event_id' => $event->eventId, 'owner' => $payload['owner']]));

            return;
        }
        // Withdrawal needs only committed local custody. Resolving the publication coordinator here
        // would also construct outbound Moderation/School clients, even with their configuration offline.
        $basis = KbPublicationBasis::query()->where('owner', 'content')->where('verdict_id', $payload['verdict_id'])
            ->where('object_revision', $payload['object_revision'])->where('school_id', $event->schoolId)->first();
        $modules = $this->modules->accepted($event);
        // Response replays and a new QA of identical bytes retain one exact object/material binding.
        $identities = CntModulePrescreenRequest::query()->whereIn('id', $modules->pluck('request_id'))
            ->get()->map(static fn ($request) => [$request->module_id, $request->material_basis_id, $request->school_id, $request->request['content_hash']])->unique();
        if ($identities->count() > 1 || ($basis !== null && $modules->isNotEmpty())) {
            throw new LogicException('Ambiguous Content withdrawal custody.');
        }
        if ($modules->isNotEmpty()) {
            $this->modules->handle($event, $modules->last());

            return;
        }
        if ($basis === null || ! KbReadAuthority::validBasis($basis)) {
            // No object ID on the frozen wire. Unknown/unaccepted/module/legacy custody needs recovery, never a false ACK.
            throw new LogicException('KB withdrawal has no exact accepted owner-local custody.');
        }
        // Publication acquires entry before basis. Keep that order for duplicate/reordered events and in-flight allows.
        $entry = KbEntry::query()->lockForUpdate()->findOrFail($basis->entry_id);
        $basis = KbPublicationBasis::query()->lockForUpdate()->findOrFail($basis->id);
        if (KbRevisionWithdrawal::query()->where('basis_id', $basis->id)->exists()) {
            return;
        }
        $current = $entry->status === KbEntryStatus::Published && $entry->published_basis_id === $basis->id;
        if ($current && ! KbReadAuthority::matchesEntry($basis, $entry)) {
            throw new LogicException('Current KB publication pointer has inconsistent material or scope custody.');
        }
        $effect = $current ? 'withdrawn' : ($entry->status === KbEntryStatus::PendingModeration && $entry->material_revision === $basis->object_revision ? 'publication_blocked' : 'retained_current');
        KbRevisionWithdrawal::query()->create(['basis_id' => $basis->id, 'event_id' => $event->eventId,
            'school_id' => $event->schoolId, 'effect' => $effect, 'created_at' => now('UTC')]);
        if ($current) {
            // Named autonomous edge; no fabricated human principal and no publication capability admission.
            $this->machines->fire('kb_entry.withdraw', 'kb_entry', $entry->id, null,
                ['basis_id' => $basis->id, 'event_id' => $event->eventId]);
        }
        $this->audit->write(new AuditRecord(action: 'kb_entry.withdrawal_recorded', actorId: null,
            schoolId: $event->schoolId, objectType: 'kb_entry', objectId: $entry->id,
            payload: ['event_id' => $event->eventId, 'basis_id' => $basis->id, 'verdict_id' => $basis->verdict_id,
                'object_revision' => $basis->object_revision, 'effect' => $effect]));
        $this->cache->afterWithdrawal($entry->topic_id);
    }
}
