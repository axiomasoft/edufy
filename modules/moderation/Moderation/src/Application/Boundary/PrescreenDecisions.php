<?php

declare(strict_types=1);

namespace Moderation\Application\Boundary;

use Edufy\Kernel\Audit\AuditPort;
use Edufy\Kernel\Audit\AuditRecord;
use Edufy\Kernel\Events\EventBus;
use Edufy\Kernel\Events\EventRegistry;
use Edufy\Kernel\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Moderation\Application\Prescreen\HeldWithoutCase;
use Moderation\Contracts\PrescreenGate;
use Moderation\Domain\Events\ModerationVerdictRevoked;
use Moderation\Domain\Models\HeldContent;
use Moderation\Domain\Models\PrescreenVerdict;

/**
 * C5.1 moderation boundary for product owners. Moderation owns request, verdict, revision, policy and evidence; the
 * product owner owns exposure. A request carries the owner, object id/revision, content hash and a content snapshot
 * (or a Files reference), so moderation never reads product tables. The required prescreen is synchronous: the
 * caller gets a verdict (allowed, held or rejected) in the same call. A held verdict is incomplete: exposure waits for
 * the human queue; a revoked verdict tells the owner to withdraw the current revision (moderation.verdict.revoked).
 */
final readonly class PrescreenDecisions
{
    /** Version of the moderation prescreen policy. A verdict made under an older policy is not current. */
    public const POLICY_VERSION = 1;

    public function __construct(
        private PrescreenGate $gate,
        private HeldWithoutCase $held,
        private EventBus $events,
        private EventRegistry $registry,
        private TenantContext $tenant,
        private AuditPort $audit,
    ) {}

    /**
     * @param  array<string, mixed>  $request  validated by the wire schema (moderation.prescreen.request)
     * @return array<string, mixed>
     */
    public function request(string $caller, array $request): array
    {
        if ($request['owner'] !== $caller) {
            throw new BoundaryRejected(BoundaryRejected::FORBIDDEN, '/payload/owner', 'A product owner prescreens only its own objects.');
        }
        if (isset($request['policy_version']) && $request['policy_version'] !== self::POLICY_VERSION) {
            throw new BoundaryRejected(BoundaryRejected::STALE, '/payload/policy_version', 'Moderation policy version mismatch.');
        }
        $snapshot = $request['snapshot'] ?? null;
        $filesRef = $request['files_ref'] ?? null;
        if (is_array($snapshot) === is_array($filesRef)) {
            throw new BoundaryRejected(BoundaryRejected::INVALID, '/payload', 'Exactly one of snapshot or files_ref is required.');
        }
        if (is_array($snapshot) && ! hash_equals($request['content_hash'], hash('sha256', (string) $snapshot['body']))) {
            throw new BoundaryRejected(BoundaryRejected::INVALID, '/payload/content_hash', 'content_hash is not the sha256 of the snapshot body.');
        }

        return DB::transaction(function () use ($request, $snapshot, $filesRef): array {
            $object = PrescreenVerdict::query()
                ->where('owner', $request['owner'])
                ->where('object_type', $request['object_type'])
                ->where('object_id', $request['object_id']);
            $same = (clone $object)
                ->where('object_revision', $request['object_revision'])
                ->where('content_hash', $request['content_hash'])
                ->where('policy_version', self::POLICY_VERSION)
                ->first();
            if ($same !== null) {
                return $this->view($same);
            }
            if ((clone $object)->where('object_revision', '>', $request['object_revision'])->exists()) {
                throw new BoundaryRejected(BoundaryRejected::STALE, '/payload/object_revision', 'A newer revision of this object was already prescreened.');
            }
            if ((clone $object)->where('object_revision', $request['object_revision'])->where('content_hash', '!=', $request['content_hash'])->exists()) {
                throw new BoundaryRejected(BoundaryRejected::CONFLICT, '/payload/content_hash', 'The same revision was prescreened with different content.');
            }

            $outcome = is_array($snapshot) ? $this->screen($request, (string) $snapshot['body']) : $this->holdFile($request, $filesRef);
            $verdict = PrescreenVerdict::query()->create([
                'school_id' => $request['school_id'] ?? null,
                'owner' => $request['owner'],
                'object_type' => $request['object_type'],
                'object_id' => $request['object_id'],
                'object_revision' => $request['object_revision'],
                'content_hash' => $request['content_hash'],
                'policy_version' => self::POLICY_VERSION,
                'source' => is_array($snapshot) ? 'snapshot' : 'files_ref',
                'verdict' => $outcome['verdict'],
                'status' => 'active',
                'held_id' => $outcome['held_id'] ?? null,
                'case_id' => $outcome['case_id'] ?? null,
                'reasons' => $outcome['reasons'] ?? null,
                'revision' => 1,
            ]);

            return $this->view($verdict) + (isset($outcome['content_out']) ? ['content_out' => $outcome['content_out']] : []);
        });
    }

    /**
     * held_prescreen_queue.enqueue: the product owner hands an object to the human queue (provider unconfigured or a
     * hold without case). The owner request id makes the command idempotent: the same request gets the same held row.
     *
     * @param  array<string, mixed>  $request
     * @return array{state: string, held_id: string, unconfigured: bool}
     */
    public function enqueueHeld(array $request): array
    {

        return DB::transaction(function () use ($request): array {
            $existing = HeldContent::query()
                ->where('request_id', $request['request_id'])
                ->where('content_ref', $request['content_ref'])
                ->value('id');
            if (is_string($existing)) {
                return ['state' => 'held', 'held_id' => $existing, 'unconfigured' => true];
            }

            return $this->held->enqueue(request: $request);
        });
    }

    /** @return array<string, mixed> */
    public function status(string $prescreenId): array
    {

        return $this->view($this->find($prescreenId));
    }

    /**
     * Human decision on a held object revision; the verdict becomes complete (allowed or rejected).
     *
     * @return array<string, mixed>
     */
    public function completeHeld(string $heldId, bool $allowed, ?string $actorId): ?array
    {
        $verdict = PrescreenVerdict::query()->where('held_id', $heldId)->where('verdict', 'held')->where('status', 'active')->first();
        if ($verdict === null) {
            return null;
        }
        $verdict->forceFill(['verdict' => $allowed ? 'allowed' : 'rejected', 'revision' => $verdict->revision + 1])->save();
        $this->auditPort()->write(new AuditRecord(
            action: 'moderation.prescreen.held_resolved', actorId: $actorId, schoolId: $verdict->school_id,
            objectType: 'mod_prescreen_verdicts', objectId: $verdict->id, payload: ['verdict' => $verdict->verdict],
        ));

        return $this->view($verdict);
    }

    /**
     * Named, idempotent revoke: a moderator turns an allowed verdict negative. The product owner withdraws exposure of
     * that revision when it consumes moderation.verdict.revoked (same transaction as the verdict change: outbox).
     *
     * @return array<string, mixed>
     */
    public function revoke(string $prescreenId, string $actorId, ?int $expectedRevision, string $reason): array
    {

        return DB::transaction(function () use ($prescreenId, $actorId, $expectedRevision, $reason): array {
            $verdict = $this->find($prescreenId);
            if ($verdict->status === 'revoked') {
                return $this->view($verdict);
            }
            if ($expectedRevision !== null && $expectedRevision !== $verdict->revision) {
                throw new BoundaryRejected(BoundaryRejected::STALE, '/expected_revision', 'The verdict changed since it was read.');
            }
            if ($verdict->verdict !== 'allowed') {
                throw new BoundaryRejected(BoundaryRejected::CONFLICT, '/payload/prescreen_id', 'Only an allowed verdict can be revoked.');
            }
            $verdict->forceFill([
                'verdict' => 'rejected',
                'status' => 'revoked',
                'revision' => $verdict->revision + 1,
                'revoke_reason' => $reason,
                'revoked_at' => now('UTC'),
            ])->save();
            $this->auditPort()->write(new AuditRecord(
                action: 'moderation.verdict.revoked', actorId: $actorId, schoolId: $verdict->school_id,
                objectType: 'mod_prescreen_verdicts', objectId: $verdict->id, payload: ['reason' => $reason, 'object_revision' => $verdict->object_revision],
            ));
            $this->events->publish(new ModerationVerdictRevoked(
                tenant: $this->tenant,
                registry: $this->registry,
                payload: array_filter([
                    'verdict_id' => $verdict->id,
                    'owner' => $verdict->owner,
                    'object_revision' => $verdict->object_revision,
                    'school_id' => $verdict->school_id,
                ], static fn (mixed $value): bool => $value !== null),
                actor: ['type' => 'user', 'id' => $actorId],
            ));

            return $this->view($verdict);
        });
    }

    /**
     * @param  array<string, mixed>  $request
     * @return array{verdict: string, held_id?: string, case_id?: string, reasons?: list<string>, content_out?: string}
     */
    private function screen(array $request, string $body): array
    {
        $schoolId = $request['school_id'] ?? null;
        if (! is_string($schoolId)) {
            // Platform content (no school) has no AI entitlement contour: the mandatory gate holds it for a human.
            return $this->holdBody($request, $body, $request['object_id']);
        }
        $result = $this->gate->screen(request: [
            'school_id' => $schoolId,
            'surface' => $request['surface'],
            'content_ref' => $this->contentRef($request),
            'body' => $body,
            'age_band' => $request['age_band'],
            'minor_surface' => $request['minor_surface'],
            'request_id' => (string) Str::uuid7(),
            'subject_type' => $request['object_type'],
        ]);
        $state = $result['state'] ?? 'held';

        return array_filter([
            'verdict' => match ($state) {
                'published' => 'allowed',
                'rejected' => 'rejected',
                default => 'held',
            },
            'held_id' => is_string($result['held_id'] ?? null) ? $result['held_id'] : null,
            'case_id' => is_string($result['case_id'] ?? null) ? $result['case_id'] : null,
            'reasons' => is_array($result['reasons'] ?? null) ? array_values(array_map('strval', $result['reasons'])) : null,
            'content_out' => $state === 'published' && is_string($result['published_body'] ?? null) && $result['published_body'] !== $body ? $result['published_body'] : null,
        ], static fn (mixed $value): bool => $value !== null);
    }

    /**
     * @param  array<string, mixed>  $request
     * @param  array<string, mixed>  $filesRef
     * @return array{verdict: string, held_id: string}
     */
    private function holdFile(array $request, array $filesRef): array
    {
        // A Files reference (K2) is not read by the synchronous gate; a human reviews it through Files.
        return $this->holdBody($request, '', (string) $filesRef['file_id']);
    }

    /**
     * @param  array<string, mixed>  $request
     * @return array{verdict: string, held_id: string}
     */
    private function holdBody(array $request, string $body, string $ref): array
    {
        $held = $this->held->enqueue(request: [
            'school_id' => $request['school_id'] ?? null,
            'surface' => $request['surface'],
            'content_ref' => mb_substr($ref, 0, 40),
            'body' => $body,
            'original_body' => $body,
            'request_id' => (string) Str::uuid7(),
            'minor_surface' => $request['minor_surface'],
        ]);

        return ['verdict' => 'held', 'held_id' => $held['held_id']];
    }

    /** @param array<string, mixed> $request */
    private function contentRef(array $request): string
    {
        return mb_substr((string) $request['object_id'], 0, 40);
    }

    private function find(string $prescreenId): PrescreenVerdict
    {
        $verdict = Str::isUuid($prescreenId) ? PrescreenVerdict::query()->find($prescreenId) : null;
        if ($verdict === null) {
            throw new BoundaryRejected(BoundaryRejected::NOT_FOUND, '/payload/prescreen_id', 'Unknown prescreen id in this scope.');
        }

        return $verdict;
    }

    /** @return array<string, mixed> */
    private function view(PrescreenVerdict $verdict): array
    {
        $newer = PrescreenVerdict::query()
            ->where('owner', $verdict->owner)
            ->where('object_type', $verdict->object_type)
            ->where('object_id', $verdict->object_id)
            ->where('object_revision', '>', $verdict->object_revision)
            ->exists();

        return [
            'prescreen_id' => $verdict->id,
            'verdict' => $verdict->verdict,
            'status' => $verdict->status,
            'complete' => $verdict->verdict !== 'held',
            'current' => $verdict->status === 'active' && $verdict->policy_version === self::POLICY_VERSION && ! $newer,
            'object_revision' => $verdict->object_revision,
            'policy_version' => $verdict->policy_version,
            'revision' => $verdict->revision,
            'held_id' => $verdict->held_id,
            'reasons' => $verdict->reasons ?? [],
        ];
    }

    private function auditPort(): AuditPort
    {
        return $this->audit;
    }
}
