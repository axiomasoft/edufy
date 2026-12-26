<?php

declare(strict_types=1);

namespace Moderation\Application\Boundary;

use Edufy\Kernel\Audit\AuditPort;
use Edufy\Kernel\Audit\AuditRecord;
use Edufy\Kernel\Events\EventBus;
use Edufy\Kernel\Events\EventRegistry;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Runtime\CapabilityUnavailable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;
use Moderation\Application\Prescreen\HeldWithoutCase;
use Moderation\Contracts\PrescreenGate;
use Moderation\Domain\Enums\PrescreenVerdict as PrescreenVerdictEnum;
use Moderation\Domain\Events\ModerationVerdictRevoked;
use Moderation\Domain\Models\HeldContent;
use Moderation\Domain\Models\PrescreenVerdict;

/**
 * moderation boundary for product owners. Moderation owns request, verdict, revision, policy and evidence; the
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
        return $this->commit($caller, $request, $this->prepare($caller, $request));
    }

    /** Durable owning attempt and external IO only; the local decision is committed separately. */
    public function prepare(string $caller, array $request): string
    {
        // Also protects a future durable wire registry: it must join the local commit phase,
        // never wrap this entire command (including Commerce/AI IO) in its transaction.
        if (DB::connection()->transactionLevel() !== 0) {
            throw new LogicException('Prescreen owner IO requires no caller transaction.');
        }
        $this->assertRequest($caller, $request);
        $snapshot = $request['snapshot'] ?? null;
        $filesRef = $request['files_ref'] ?? null;
        $tenant = $this->tenant->key();
        $binding = $this->binding($caller, $request);
        $dispatch = false;
        try {
            $verdict = DB::transaction(function () use ($request, $snapshot, $binding, &$dispatch): PrescreenVerdict {
                $this->lockObject($request);
                $this->assertLatest($request);
                $same = $this->object($request)->where('object_revision', $request['object_revision'])
                    ->where('policy_version', self::POLICY_VERSION)->first();
                if ($same !== null) {
                    $this->assertBinding($same, $binding, $request);

                    return $same;
                }
                $dispatch = true;

                // The verdict ID is the durable owning intent and stable gate request ID.
                // A started attempt is never automatically reclaimed: AgentRunner has no
                // idempotency/reconciliation protocol for an ambiguous remote success.
                return PrescreenVerdict::query()->create([
                    'school_id' => $request['school_id'] ?? null,
                    'owner' => $request['owner'],
                    'object_type' => $request['object_type'],
                    'object_id' => $request['object_id'],
                    'object_revision' => $request['object_revision'],
                    'content_hash' => $request['content_hash'],
                    'policy_version' => self::POLICY_VERSION,
                    'source' => is_array($snapshot) ? 'snapshot' : 'files_ref',
                    'verdict' => 'held',
                    'status' => 'preparing',
                    'preparation' => 'started',
                    'request_binding' => $binding,
                    'revision' => 1,
                ]);
            });
        } catch (QueryException $exception) {
            // Global object identity may already belong to another school; do not
            // bypass tenant scopes to disclose that row, and do not dispatch IO.
            if ($exception->getCode() === '23505') {
                throw new BoundaryRejected(BoundaryRejected::CONFLICT, '/payload', 'This object revision already has a different request binding.');
            }
            throw $exception;
        }

        if ($dispatch) {
            $preparedRequest = [...$request, 'request_id' => $verdict->id];
            $outcome = is_array($snapshot) ? $this->screen($preparedRequest, (string) $snapshot['body'])
                : ['verdict' => 'held', 'enqueue_hold' => true, 'hold_ref' => (string) $filesRef['file_id']];
            if ($tenant != $this->tenant->key() || DB::connection()->transactionLevel() !== 0) {
                throw new LogicException('Prescreen context changed during owner IO.');
            }
            // Retain the prepared response independently of the decision commit. A
            // failed local commit can retry this phase without calling the gate again.
            $verdict->forceFill(['prepared_outcome' => $outcome, 'preparation' => 'prepared'])->save();
        }
        if ($verdict->preparation === 'started') {
            throw new CapabilityUnavailable('moderation.prescreen.request', 'moderation', 'prescreen_attempt_in_progress_or_unknown');
        }

        return $verdict->id;
    }

    /** Pure local phase; joins the wire outcome transaction, and remains usable standalone. */
    public function commit(string $caller, array $request, string $verdictId): array
    {
        $this->assertRequest($caller, $request);
        $binding = $this->binding($caller, $request);
        $tenant = $this->tenant->key();

        return DB::transaction(function () use ($request, $binding, $verdictId, $tenant): array {
            if ($tenant != $this->tenant->key()) {
                throw new LogicException('Prescreen tenant changed before local commit.');
            }
            $this->lockObject($request);
            $this->assertLatest($request);
            $current = PrescreenVerdict::query()->lockForUpdate()->findOrFail($verdictId);
            $this->assertBinding($current, $binding, $request);
            if ($current->preparation === 'prepared') {
                $outcome = $current->prepared_outcome;
                if (($outcome['enqueue_hold'] ?? false) === true) {
                    $outcome = [...$outcome, ...$this->holdBody(
                        [...$request, 'request_id' => $current->id], (string) ($request['snapshot']['body'] ?? ''),
                        (string) ($outcome['hold_ref'] ?? $request['object_id']),
                    )];
                }
                $current->forceFill([
                    'verdict' => $outcome['verdict'],
                    'status' => 'active',
                    'held_id' => $outcome['held_id'] ?? null,
                    'case_id' => $outcome['case_id'] ?? null,
                    'reasons' => $outcome['reasons'] ?? null,
                    'preparation' => 'committed',
                ])->save();
                $this->auditPort()->write(new AuditRecord(
                    action: 'moderation.prescreen.committed', actorId: null, schoolId: $current->school_id,
                    objectType: 'mod_prescreen_verdicts', objectId: $current->id,
                    payload: ['verdict' => $current->verdict, 'object_revision' => $current->object_revision],
                ));
            }

            return $this->view($current);
        });
    }

    /**
     * Local result authority before wire replay. A cached allow cannot survive a
     * newer object revision, a revoke, or a human change to the stored verdict.
     * No external collaborator or registry transaction is needed for this read.
     *
     * @param  array<string, mixed>  $request
     */
    public function authorizationBinding(string $caller, array $request, bool $lock = false): string
    {
        $this->assertRequest($caller, $request);
        if ($lock) {
            $this->lockObject($request);
        }
        $this->assertLatest($request);
        $binding = $this->binding($caller, $request);
        $query = $this->object($request)->where('object_revision', $request['object_revision'])
            ->where('policy_version', self::POLICY_VERSION);
        $same = ($lock ? $query->lockForUpdate() : $query)->first();
        if ($same !== null) {
            $this->assertBinding($same, $binding, $request);
        }

        return 'service:'.$caller.':prescreen:'.$binding.':'.($same?->revision ?? 1).':'
            .($same?->status === 'revoked' ? 'revoked' : 'active');
    }

    /** @param array<string, mixed> $request */
    private function assertRequest(string $caller, array $request): void
    {
        if ($request['owner'] !== $caller) {
            throw new BoundaryRejected(BoundaryRejected::FORBIDDEN, '/payload/owner', 'A product owner prescreens only its own objects.');
        }
        if (isset($request['policy_version']) && $request['policy_version'] !== self::POLICY_VERSION) {
            throw new BoundaryRejected(BoundaryRejected::STALE, '/payload/policy_version', 'Moderation policy version mismatch.');
        }
        if (($request['school_id'] ?? null) !== $this->tenant->key()->storedId()) {
            throw new BoundaryRejected(BoundaryRejected::FORBIDDEN, '/payload/school_id', 'Prescreen school must match the trusted tenant.');
        }
        $snapshot = $request['snapshot'] ?? null;
        if (is_array($snapshot) === is_array($request['files_ref'] ?? null)) {
            throw new BoundaryRejected(BoundaryRejected::INVALID, '/payload', 'Exactly one of snapshot or files_ref is required.');
        }
        if (is_array($snapshot) && ! hash_equals($request['content_hash'], hash('sha256', (string) $snapshot['body']))) {
            throw new BoundaryRejected(BoundaryRejected::INVALID, '/payload/content_hash', 'content_hash is not the sha256 of the snapshot body.');
        }
    }

    /** @param array<string, mixed> $request */
    private function object(array $request): Builder
    {
        return PrescreenVerdict::query()->where('owner', $request['owner'])
            ->where('object_type', $request['object_type'])->where('object_id', $request['object_id']);
    }

    /** @param array<string, mixed> $request */
    private function lockObject(array $request): void
    {
        DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', [
            'moderation.prescreen:'.json_encode([$request['owner'], $request['object_type'], $request['object_id']], JSON_THROW_ON_ERROR),
        ]);
    }

    /** @param array<string, mixed> $request */
    private function assertLatest(array $request): void
    {
        if ($this->object($request)->where('object_revision', '>', $request['object_revision'])->exists()) {
            throw new BoundaryRejected(BoundaryRejected::STALE, '/payload/object_revision', 'A newer revision of this object was already requested.');
        }
        if ($this->object($request)->where('object_revision', $request['object_revision'])->where('content_hash', '!=', $request['content_hash'])->exists()) {
            throw new BoundaryRejected(BoundaryRejected::CONFLICT, '/payload/content_hash', 'The same revision was requested with different content.');
        }
    }

    /** @param array<string, mixed> $request */
    private function binding(string $caller, array $request): string
    {
        return hash('sha256', json_encode([
            $caller, $request['owner'], $request['object_type'], $request['object_id'], $request['object_revision'],
            $request['content_hash'], self::POLICY_VERSION, $request['school_id'] ?? null,
            $request['age_band'], $request['surface'], $request['minor_surface'],
            isset($request['snapshot']) ? 'snapshot' : 'files_ref',
            $request['files_ref']['file_id'] ?? null, $request['files_ref']['version'] ?? null,
        ], JSON_THROW_ON_ERROR));
    }

    /** @param array<string, mixed> $request */
    private function assertBinding(PrescreenVerdict $verdict, string $binding, array $request): void
    {
        if ($verdict->owner !== $request['owner'] || $verdict->object_type !== $request['object_type']
            || $verdict->object_id !== $request['object_id'] || $verdict->object_revision !== $request['object_revision']
            || $verdict->content_hash !== $request['content_hash'] || $verdict->policy_version !== self::POLICY_VERSION
            || $verdict->school_id !== ($request['school_id'] ?? null)
            || $verdict->source !== (isset($request['snapshot']) ? 'snapshot' : 'files_ref')
            || ($verdict->request_binding !== null && ! hash_equals($verdict->request_binding, $binding))) {
            throw new BoundaryRejected(BoundaryRejected::CONFLICT, '/payload', 'Prescreen request binding changed.');
        }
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

    /**
     * Baseline non-content verdict metadata. The rewritten content belongs to the original owner request (and its
     * durable replay); a status reader, possibly another owner in the same school, never receives it.
     *
     * @return array<string, mixed>
     */
    public function status(string $prescreenId): array
    {
        return $this->view($this->find($prescreenId), content: false);
    }

    /**
     * Human decision on a held object revision; the verdict becomes complete (allowed or rejected).
     *
     * @return array<string, mixed>
     */
    public function completeHeld(string $heldId, bool $allowed, ?string $actorId): ?array
    {
        $verdict = PrescreenVerdict::query()->where('held_id', $heldId)->where('verdict', 'held')->where('status', 'active')->lockForUpdate()->first();
        if ($verdict === null) {
            return null;
        }
        $this->lockObject(['owner' => $verdict->owner, 'object_type' => $verdict->object_type, 'object_id' => $verdict->object_id]);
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
            $verdict = Str::isUuid($prescreenId) ? PrescreenVerdict::query()->lockForUpdate()->find($prescreenId) : null;
            if ($verdict === null) {
                throw new BoundaryRejected(BoundaryRejected::NOT_FOUND, '/payload/prescreen_id', 'Unknown prescreen id in this scope.');
            }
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
            return ['verdict' => 'held', 'enqueue_hold' => true];
        }
        $result = $this->gate->screen(request: [
            'school_id' => $schoolId,
            'surface' => $request['surface'],
            'content_ref' => $this->contentRef($request),
            'body' => $body,
            'age_band' => $request['age_band'],
            'minor_surface' => $request['minor_surface'],
            'request_id' => $request['request_id'],
            'subject_type' => $request['object_type'],
            // Owner-local instruction only, never part of the wire/provider input:
            // held row, audit, verdict and outbox belong to the final local commit.
            'defer_local_hold' => true,
        ]);
        $state = $result['state'] ?? 'held';

        return array_filter([
            'verdict' => PrescreenVerdictEnum::fromGateState((string) $state)->value,
            'held_id' => is_string($result['held_id'] ?? null) ? $result['held_id'] : null,
            'case_id' => is_string($result['case_id'] ?? null) ? $result['case_id'] : null,
            'reasons' => is_array($result['reasons'] ?? null) ? array_values(array_map('strval', $result['reasons'])) : null,
            'content_out' => $state === 'published' && is_string($result['published_body'] ?? null) && $result['published_body'] !== $body ? $result['published_body'] : null,
            'enqueue_hold' => $state === 'held' && ! isset($result['held_id']) && ! isset($result['case_id']),
        ], static fn (mixed $value): bool => $value !== null);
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
            'request_id' => $request['request_id'],
            'minor_surface' => $request['minor_surface'] || $request['age_band'] !== 'adult',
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
    private function view(PrescreenVerdict $verdict, bool $content = true): array
    {
        if ($verdict->preparation !== 'committed') {
            throw new CapabilityUnavailable('moderation.prescreen.status', 'moderation', 'prescreen_not_committed');
        }
        $newer = PrescreenVerdict::query()
            ->where('owner', $verdict->owner)
            ->where('object_type', $verdict->object_type)
            ->where('object_id', $verdict->object_id)
            ->where('object_revision', '>', $verdict->object_revision)
            ->exists();

        $verdictEnum = PrescreenVerdictEnum::from($verdict->verdict);

        return (new PrescreenDecisionDto(
            prescreenId: $verdict->id,
            verdict: $verdictEnum,
            status: $verdict->status,
            current: $verdict->status === 'active' && $verdict->policy_version === self::POLICY_VERSION && ! $newer,
            objectRevision: $verdict->object_revision,
            policyVersion: $verdict->policy_version,
            revision: $verdict->revision,
            heldId: $verdict->held_id,
            reasons: $verdict->reasons ?? [],
            contentOut: $content && $verdictEnum === PrescreenVerdictEnum::Allowed && $verdict->status === 'active' && ! $newer
                && isset($verdict->prepared_outcome['content_out']) ? $verdict->prepared_outcome['content_out'] : null,
        ))->toArray();
    }

    private function auditPort(): AuditPort
    {
        return $this->audit;
    }
}
