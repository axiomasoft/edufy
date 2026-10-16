<?php

declare(strict_types=1);

namespace Government\Application\Vetting;

use Edufy\Kernel\Audit\AuditPort;
use Edufy\Kernel\Audit\AuditRecord;
use Edufy\Kernel\Events\EventBus;
use Edufy\Kernel\Events\EventRegistry;
use Edufy\Kernel\StateMachine\StateMachinePort;
use Edufy\Kernel\Tenancy\TenantContext;
use Government\Application\Ports\Files\ReplaceAttachments;
use Government\Application\Ports\Files\ResolveDownload;
use Government\Application\Ports\Identity\PlatformAdministratorDirectory;
use Government\Application\Ports\School\PrescreenPort;
use Government\Authorization\MinistryContextualRoleGrantSource;
use Government\Contracts\MinistryVettingProcess;
use Government\Contracts\PreparedFileBinding;
use Government\Domain\Events\MinistryStaffChanged;
use Government\Domain\Events\MinistryVerificationUpdated;
use Government\Domain\Events\MinistryVettingNotificationRequested;
use Government\Domain\Fsm\Guards\MinistryVettingGuard;
use Government\Domain\Fsm\Policies\MinistryVettingPolicy;
use Government\Domain\Models\MinistryStaff;
use Government\Domain\Models\MinistryStaffVerification;
use Government\Infrastructure\Composition\GovernmentAdmission;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;
use Throwable;

final readonly class MinistryVettingProcessHandler implements MinistryVettingProcess
{
    public function __construct(
        private StateMachinePort|\Closure|null $machines = null, private PrescreenPort|\Closure|null $prescreen = null,
        private ReplaceAttachments|\Closure|null $files = null, private ResolveDownload|\Closure|null $downloads = null,
        private MinistryVettingGuard|\Closure|null $guard = null, private MinistryVettingPolicy|\Closure|null $policy = null,
        private AuditPort|\Closure|null $audit = null, private EventBus|\Closure|null $events = null, private EventRegistry|\Closure|null $registry = null,
        private TenantContext|\Closure|null $tenant = null,
        private PlatformAdministratorDirectory|\Closure|null $administrators = null,
        private ?PreparedFileBinding $binding = null,
    ) {
        GovernmentAdmission::require('government.vetting.execute');
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function submit(array $payload, string $actorId): string
    {
        GovernmentAdmission::require('government.vetting.execute');

        return $this->machines()->create(edge: 'gov_vetting.submit', subjectType: 'gov_vetting', payload: $payload, actorId: $actorId);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function fire(string $edge, string $verificationId, array $payload, string $actorId): string
    {
        GovernmentAdmission::require('government.vetting.execute');
        if (! in_array($edge, ['gov_vetting.request_changes', 'gov_vetting.resubmit', 'gov_vetting.approve', 'gov_vetting.reject', 'gov_vetting.revoke', 'gov_vetting.withdraw'], true)) {
            throw new LogicException('System transitions are not user commands.');
        }

        if ($edge === 'gov_vetting.approve') {
            return $this->approveWithBinding($verificationId, $payload, $actorId);
        }

        return $this->fireLocked($edge, $verificationId, $payload, $actorId);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function approveWithBinding(string $verificationId, array $payload, string $actorId): string
    {
        $operationId = $payload['prepared_operation_id'] ?? null;
        if (! is_string($operationId) || $operationId === '') {
            return $this->fireLocked('gov_vetting.approve', $verificationId, $payload, $actorId);
        }
        $verification = MinistryStaffVerification::query()->findOrFail($verificationId);
        if (! $this->policy()->reviewer(actorId: $actorId, subject: $verification->attributesToArray())) {
            throw new LogicException('Policy rejected approval replay.');
        }
        $binding = $this->binding ?? app(PreparedFileBinding::class);
        $hash = $this->requestHash($payload, $verificationId, $operationId, $actorId);
        $stored = $binding->stored('ministry_staff_verification', $verificationId, $operationId, $hash);
        if ($stored !== null) {
            return $stored;
        }
        try {
            return $binding->retry(fn (): string => $this->fireLocked('gov_vetting.approve', $verificationId, [...$payload, '_request_hash' => $hash], $actorId));
        } catch (LogicException $exception) {
            $stored = $binding->stored('ministry_staff_verification', $verificationId, $operationId, $hash);

            return $stored ?? throw $exception;
        }
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function fireLocked(string $edge, string $verificationId, array $payload, string $actorId): string
    {
        return DB::transaction(function () use ($edge, $verificationId, $payload, $actorId): string {
            $v = MinistryStaffVerification::query()->lockForUpdate()->findOrFail($verificationId);
            // Retried decisions recheck authority and never replay durable effects.
            if ($edge === 'gov_vetting.approve' && $v->status === 'approved') {
                if (! $this->policy()->reviewer(actorId: $actorId, subject: $v->attributesToArray())) {
                    throw new LogicException('Policy rejected repeated approval.');
                }

                return 'approved';
            }

            return $this->machines()->fire(edge: $edge, subjectType: 'gov_vetting', subjectId: $verificationId,
                actorId: $actorId, payload: [...$payload, '_actor_id' => $actorId]);
        });
    }

    public function startPrescreen(string $verificationId): string
    {
        GovernmentAdmission::require('government.vetting.execute');
        $generation = (string) Str::uuid7();
        $this->machines()->fire(edge: 'gov_vetting.start_prescreen', subjectType: 'gov_vetting', subjectId: $verificationId,
            payload: ['request_id' => $generation]);
        $verification = MinistryStaffVerification::query()->findOrFail($verificationId);
        try {
            $result = $this->prescreen()->start(verification: [...$verification->attributesToArray(),
                'content' => ['kind' => 'profile_field', 'text' => $verification->basis_reference],
                'media' => $verification->basis_file_id === null ? [] : [['file_id' => $verification->basis_file_id]],
                'actor' => ['age_band' => 'adult']]);
        } catch (Throwable) {
            $result = ['unconfigured' => true];
        }
        $verdict = ($result['unconfigured'] ?? false) ? null : ($result['verdict'] ?? null);
        if ($verdict === 'hold' && (! is_string($result['case_id'] ?? null) || $result['case_id'] === '')) {
            $verdict = null;
        }
        $verb = match ($verdict) {
            'allow' => 'prescreen_allow', 'hold' => 'prescreen_hold', 'reject' => 'prescreen_reject', default => 'prescreen_allow'
        };

        return $this->machines()->fire(edge: 'gov_vetting.'.$verb, subjectType: 'gov_vetting', subjectId: $verificationId,
            payload: [...$result, '_incomplete' => ! in_array($verdict, ['allow', 'hold', 'reject'], true),
                '_expected_request_id' => $generation, '_expected_basis_revision' => $verification->basis_revision]);
    }

    /**
     * @param  array<string, mixed>  $resolution
     */
    public function applyModerationResolution(string $verificationId, array $resolution): string
    {
        GovernmentAdmission::require('government.vetting.execute');
        $verb = match ($resolution['verdict'] ?? null) {
            'allow' => 'prescreen_resolved_allow', 'reject' => 'prescreen_resolved_reject',
            default => throw new LogicException('Unrecognized moderation resolution.'),
        };

        return $this->machines()->fire(edge: 'gov_vetting.'.$verb, subjectType: 'gov_vetting', subjectId: $verificationId, payload: $resolution);
    }

    public function expire(string $membershipId): string
    {
        GovernmentAdmission::require('government.vetting.execute');

        return DB::transaction(function () use ($membershipId): string {
            $m = MinistryStaff::query()->lockForUpdate()->findOrFail($membershipId);
            if (! $this->policy()->system(actorId: null)) {
                throw new LogicException('Expiry requires the platform system context.');
            }
            if (! $m->is_active) {
                return 'closed';
            }

            return $this->machines()->fire(edge: 'gov_vetting.expire', subjectType: 'gov_membership', subjectId: $membershipId,
                payload: ['_closed_at' => ($m->expires_at ?? throw new LogicException('Membership lacks expiry.'))->toDateString(), '_actor_id' => null]);
        });
    }

    /** Called exclusively by the named creation Action. */
    /**
     * @param  array<array-key, mixed>  $payload
     */
    public function submitAction(array $payload, ?string $actorId): string
    {
        GovernmentAdmission::require('government.vetting.execute');
        $this->lockPair(userId: $this->requiredString($payload, 'user_id'), ministryId: $this->requiredString($payload, 'ministry_id'));
        if (! $this->guard()->creation($payload)) {
            throw new LogicException('A nonterminal verification already exists.');
        }
        $v = MinistryStaffVerification::query()->create([
            ...$this->basis($payload), 'user_id' => $this->requiredString($payload, 'user_id'), 'ministry_id' => $this->requiredString($payload, 'ministry_id'),
            'submitted_by' => $actorId, 'submitted_at' => now(), 'status' => 'submitted',
        ]);
        $this->replaceBasis(verification: $v);
        $this->emit(subject: $v->attributesToArray(), status: 'submitted', actorId: $actorId);

        return $v->id;
    }

    /**
     * @param  array<array-key, mixed>  $subject
     * @param  array<array-key, mixed>  $payload
     */
    public function transitionAction(string $verb, string $status, array $subject, array $payload): void
    {
        GovernmentAdmission::require('government.vetting.execute');
        $actor = is_string($payload['_actor_id'] ?? null) ? $payload['_actor_id'] : null;
        $updates = [];
        if ($verb === 'start_prescreen') {
            $updates = ['request_id' => $payload['request_id'], 'case_id' => null, 'prescreen_completed' => false, 'prescreen_started_at' => now()];
        } elseif (str_starts_with($verb, 'prescreen_')) {
            $incomplete = ($payload['_incomplete'] ?? false) === true;
            $updates = ['prescreen_completed' => ! $incomplete && ($payload['verdict'] ?? null) === 'allow',
                'review_notes' => $incomplete ? 'Prescreen incomplete; approval is blocked.' : implode("\n", array_filter(is_array($payload['reasons'] ?? null) ? $payload['reasons'] : [], 'is_string'))];
            if ($verb === 'prescreen_hold') {
                $updates['case_id'] = $payload['case_id'];
                $updates['request_id'] = $payload['request_id'] ?? $subject['request_id'];
            }
        } elseif ($verb === 'resubmit') {
            $updates = [...$this->basis($payload), 'basis_revision' => $subject['basis_revision'] + 1,
                'submitted_at' => now(), 'request_id' => null, 'case_id' => null,
                'prescreen_completed' => false, 'basis_verified_at' => null, 'basis_verified_offline' => false, 'reviewed_by' => null, 'review_notes' => null];
        } else {
            $updates = ['review_notes' => $payload['review_notes'] ?? null];
            if (in_array($status, ['approved', 'rejected', 'withdrawn'], true)) {
                $updates += ['reviewed_by' => $verb === 'withdraw' ? null : $actor, 'resolved_at' => now()];
            }
        }
        $v = MinistryStaffVerification::query()->findOrFail($this->requiredString($subject, 'id'));
        if ($verb === 'approve') {
            $actor = $this->requiredString($payload, '_actor_id');
            $this->lockPair(userId: $this->requiredString($subject, 'user_id'), ministryId: $this->requiredString($subject, 'ministry_id'));
            $this->replaceBasis(verification: $v);
            if ($v->basis_file_id !== null && (! is_string($payload['prepared_operation_id'] ?? null) || $payload['prepared_operation_id'] === '')) {
                throw new LogicException('Approval of a documentary file requires a prepared binding.');
            }
            $expires = $this->guard()->expiry(requested: $this->requiredString($subject, 'requested_until'));
            $previous = MinistryStaff::query()->where('user_id', $v->user_id)->where('ministry_id', $v->ministry_id)->where('is_active', true)->lockForUpdate()->first();
            if ($previous !== null) {
                if (($previous->expires_at ?? throw new LogicException('Membership lacks expiry.'))->toDateString() < today()->toDateString()) {
                    $this->expire(membershipId: $previous->id);
                } else {
                    $this->close(membership: $previous, actorId: $actor);
                }
            }
            $updates += ['basis_verified_at' => now(), 'basis_verified_offline' => ($payload['basis_verified_offline'] ?? false) === true];
            $v->update($updates);
            $this->bindPrepared($subject, $payload, $actor);
            $m = MinistryStaff::query()->create(['user_id' => $v->user_id, 'ministry_id' => $v->ministry_id,
                'verification_id' => $v->id, 'appointed_at' => today()->toDateString(), 'expires_at' => $expires,
                'position' => $v->position, 'is_active' => true, 'revoked_at' => null]);
            $this->record(membership: $m->attributesToArray(), actorId: $actor, kind: 'appointed');
        } else {
            $v->update($updates);
            if ($verb === 'resubmit') {
                $this->replaceBasis(verification: $v);
            }
            if ($verb === 'revoke') {
                $actor = $this->requiredString($payload, '_actor_id');
                $this->lockPair(userId: $this->requiredString($subject, 'user_id'), ministryId: $this->requiredString($subject, 'ministry_id'));
                $m = MinistryStaff::query()->where('verification_id', $this->requiredString($subject, 'id'))->where('is_active', true)->lockForUpdate()->first();
                if ($m !== null) {
                    $this->close(membership: $m, actorId: $actor);
                }
            }
        }
        $this->emit(subject: $subject, status: $status, actorId: $actor);
    }

    /**
     * @param  array<array-key, mixed>  $subject
     * @param  array<array-key, mixed>  $payload
     */
    public function closeAction(array $subject, array $payload, string $kind): void
    {
        GovernmentAdmission::require('government.vetting.execute');
        $this->record(membership: $subject, actorId: is_string($payload['_actor_id'] ?? null) ? $payload['_actor_id'] : null, kind: $kind);
    }

    /**
     * @param  array<array-key, mixed>  $subject
     * @param  array<array-key, mixed>  $payload
     */
    private function bindPrepared(array $subject, array $payload, string $actorId): void
    {
        $operationId = $payload['prepared_operation_id'] ?? null;
        if (! is_string($operationId) || $operationId === '') {
            return;
        }
        if (! is_int($payload['expected_revision'] ?? null) || ! is_string($payload['_request_hash'] ?? null)) {
            throw new LogicException('Approval binding requires a revision and request hash.');
        }
        ($this->binding ?? app(PreparedFileBinding::class))->commit(
            actorId: $actorId,
            objectType: 'ministry_staff_verification',
            objectId: $this->requiredString($subject, 'id'),
            scopeType: 'ministry',
            scopeId: $this->requiredString($subject, 'ministry_id'),
            operationId: $operationId,
            expectedRevision: $payload['expected_revision'],
            requestHash: $payload['_request_hash'],
        );
    }

    /** @param array<string, mixed> $payload */
    private function requestHash(array $payload, string $objectId, string $operationId, string $actorId): string
    {
        return hash('sha256', json_encode([
            'command' => 'gov_vetting.approve', 'object_id' => $objectId, 'operation_id' => $operationId,
            'actor_id' => $actorId, 'expected_revision' => $payload['expected_revision'] ?? null,
            'basis_verified' => ($payload['basis_verified'] ?? false) === true,
            'basis_verified_offline' => ($payload['basis_verified_offline'] ?? false) === true,
            'review_notes' => $payload['review_notes'] ?? null,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    private function close(MinistryStaff $membership, string $actorId): void
    {
        $this->machines()->fire(edge: 'gov_vetting.revoke', subjectType: 'gov_membership', subjectId: $membership->id,
            actorId: $actorId, payload: ['_closed_at' => today()->toDateString(), '_actor_id' => $actorId]);
    }

    /** @param array<array-key, mixed> $values */
    private function requiredString(array $values, string $key): string
    {
        $value = $values[$key] ?? null;

        return is_string($value) && $value !== '' ? $value : throw new LogicException('Missing string field: '.$key);
    }

    private function lockPair(string $userId, string $ministryId): void
    {
        DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', ['gov-vetting:'.$userId.':'.$ministryId]);
    }

    /**
     * @param  array<array-key, mixed>  $p
     * @return array<string, mixed>
     */
    private function basis(array $p): array
    {
        return ['basis_kind' => $p['basis_kind'], 'basis_reference' => trim($this->requiredString($p, 'basis_reference')),
            'basis_file_id' => $p['basis_file_id'] ?? null, 'requested_until' => $p['requested_until'], 'position' => $p['position'] ?? null];
    }

    private function replaceBasis(MinistryStaffVerification $verification): void
    {
        $this->files()->replace(attachableType: MinistryStaffVerification::class, attachableId: $verification->id,
            fileIds: $verification->basis_file_id === null ? [] : [$verification->basis_file_id]);
    }

    /**
     * @param  array<array-key, mixed>  $membership
     */
    private function record(array $membership, ?string $actorId, string $kind): void
    {
        $eventId = (string) Str::uuid7();
        $this->audit()->write(new AuditRecord(action: 'gov_staff.'.$kind, actorId: $actorId,
            actorRole: $actorId === null ? 'system' : 'platform_admin', panel: 'platform', accessKind: 'write',
            objectType: 'idt_ministry_staff', objectId: $this->requiredString($membership, 'id'), scopeType: 'ministry', scopeId: $this->requiredString($membership, 'ministry_id'),
            payload: ['verification_id' => $membership['verification_id'], 'event_id' => $eventId, 'expires_at' => $membership['expires_at']]));
        $this->events()->publish(new MinistryStaffChanged(tenant: $this->tenant(), registry: $this->registry(),
            payload: ['user_id' => $membership['user_id'], 'ministry_id' => $this->requiredString($membership, 'ministry_id'),
                'verification_id' => $membership['verification_id'], 'membership_id' => $this->requiredString($membership, 'id'), 'status' => $kind],
            actor: ['type' => $actorId === null ? 'system' : 'user', 'id' => $actorId], eventId: $eventId));
        $this->notify(subject: [...$membership, 'id' => $membership['verification_id']], status: $kind);
    }

    /**
     * @param  array<array-key, mixed>  $subject
     */
    private function emit(array $subject, string $status, ?string $actorId): void
    {
        $this->events()->publish(new MinistryVerificationUpdated(tenant: $this->tenant(), registry: $this->registry(),
            payload: ['user_id' => $this->requiredString($subject, 'user_id'), 'ministry_id' => $this->requiredString($subject, 'ministry_id'), 'verification_id' => $this->requiredString($subject, 'id'), 'status' => $status],
            actor: ['type' => $actorId === null ? 'system' : 'user', 'id' => $actorId]));
        $this->notify(subject: $subject, status: $status);
    }

    /**
     * @param  array<array-key, mixed>  $subject
     */
    private function notify(array $subject, string $status): void
    {
        // One addressed event uses Notifications' existing user route. No documents
        // or stale reviewer grants cross the event boundary.
        $ids = [$this->requiredString($subject, 'user_id')];
        if (in_array($status, ['submitted', 'in_review'], true)) {
            $ids = array_merge($ids, $this->administrators()->administratorIds());
        }
        if (in_array($status, ['appointed', 'revoked', 'expired'], true)) {
            foreach (MinistryStaff::query()->where('ministry_id', $this->requiredString($subject, 'ministry_id'))->where('is_active', true)->get() as $membership) {
                if (app(MinistryContextualRoleGrantSource::class)->membershipGrantsRole(membership: $membership)) {
                    $ids[] = $membership->user_id;
                }
            }
        }
        foreach (array_unique($ids) as $recipientId) {
            $this->events()->publish(new MinistryVettingNotificationRequested(tenant: $this->tenant(), registry: $this->registry(),
                payload: ['user_id' => $recipientId, 'ministry_id' => $this->requiredString($subject, 'ministry_id'), 'verification_id' => $this->requiredString($subject, 'id'), 'status' => $status]));
        }
    }

    private function machines(): StateMachinePort
    {
        return GovernmentAdmission::resolve($this->machines, StateMachinePort::class);
    }

    private function prescreen(): PrescreenPort
    {
        return GovernmentAdmission::resolve($this->prescreen, PrescreenPort::class);
    }

    private function files(): ReplaceAttachments
    {
        return GovernmentAdmission::resolve($this->files, ReplaceAttachments::class);
    }

    private function guard(): MinistryVettingGuard
    {
        return GovernmentAdmission::resolve($this->guard, MinistryVettingGuard::class);
    }

    private function policy(): MinistryVettingPolicy
    {
        return GovernmentAdmission::resolve($this->policy, MinistryVettingPolicy::class);
    }

    private function audit(): AuditPort
    {
        return GovernmentAdmission::resolve($this->audit, AuditPort::class);
    }

    private function events(): EventBus
    {
        return GovernmentAdmission::resolve($this->events, EventBus::class);
    }

    private function registry(): EventRegistry
    {
        return GovernmentAdmission::resolve($this->registry, EventRegistry::class);
    }

    private function tenant(): TenantContext
    {
        return GovernmentAdmission::resolve($this->tenant, TenantContext::class);
    }

    private function administrators(): PlatformAdministratorDirectory
    {
        return GovernmentAdmission::resolve($this->administrators, PlatformAdministratorDirectory::class);
    }
}
