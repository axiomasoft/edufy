<?php

declare(strict_types=1);

namespace Identity\Application\Users;

use Closure;
use DomainException;
use Edufy\Kernel\Audit\AuditPort;
use Edufy\Kernel\Audit\AuditRecord;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Runtime\ServiceCatalog;
use Identity\Application\Ports\Authorization\AuthorizationEngine;
use Identity\Application\Sessions\IdentitySessionGate;
use Identity\Domain\Models\User;
use Identity\Infrastructure\Authorization\AdminPermission;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final readonly class MergeDuplicateAccounts
{
    // Union defaults prevent Container::build() from eagerly autowiring a remote port.
    public function __construct(
        private TenantContext|Closure|null $tenant = null,
        private AuditPort|Closure|null $audit = null,
        private AuthorizationEngine|Closure|null $permissions = null,
    ) {}

    /** Confirmation is bound to the ordered source/target pair and human evidence. */
    public function merge(string $actorId, string $sourceId, string $targetId, string $confirmedPair, string $evidence): string
    {
        ServiceCatalog::requireCapability('identity.account_merge');

        if (! Str::isUuid($actorId) || ! Str::isUuid($sourceId) || ! Str::isUuid($targetId) || ! $this->tenant()->isPlatform() || $sourceId === $targetId || in_array($actorId, [$sourceId, $targetId], true)
            || $confirmedPair !== $sourceId.':'.$targetId || trim($evidence) === '') {
            throw new AuthorizationException('An explicit platform actor and confirmed duplicate pair are required.');
        }

        return $this->transaction(function () use ($actorId, $sourceId, $targetId, $evidence): string {
            // All merges serialize before discovering aliases. User rows stay locked in id order;
            // the same rows are the ones a new canonical reference locks FOR SHARE.
            DB::select("SELECT pg_advisory_xact_lock(hashtextextended('identity-account-merge', 0))");
            $rows = User::withTrashed()->whereIn('id', [$actorId, $sourceId, $targetId])
                ->orWhereIn('merged_into_id', [$sourceId, $targetId])->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $actor = $rows->get($actorId);
            if ($actor === null || $actor->deleted_at !== null || ! $actor->is_platform_admin || $actor->merged_into_id !== null) {
                throw new AuthorizationException('Account merge actor denied.');
            }
            if (! $this->permissions()->grants(user: $actor, panelId: 'admin', permission: 'admin.'.AdminPermission::AccountMerge->value)) {
                throw new AuthorizationException('Account merge permission denied.');
            }
            $source = $rows->get($sourceId);
            $target = $rows->get($targetId);
            if ($source === null || $target === null || $source->deleted_at !== null || $target->deleted_at !== null || $target->merged_into_id !== null) {
                throw new DomainException('Merge requires two live accounts and a canonical target.');
            }
            if ($source->merged_into_id === $targetId) {
                return $targetId;
            }
            if ($source->merged_into_id !== null) {
                throw new DomainException('An alias cannot be merged again to another target.');
            }
            User::withTrashed()->where('merged_into_id', $sourceId)->update(['merged_into_id' => $targetId]);
            $source->forceFill([
                'merged_into_id' => $targetId,
                'merged_at' => now(),
                'remember_token' => null,
                'principal_revision' => $source->principal_revision + 1,
            ])->save();
            (new IdentitySessionGate)->revokeAccount($sourceId);
            $this->audit()->write(new AuditRecord(action: 'identity.account.merged', actorId: $actorId,
                actorRole: 'platform_admin', panel: 'admin', objectType: 'user', objectId: $sourceId,
                scopeType: 'platform', payload: ['source_id' => $sourceId, 'target_id' => $targetId, 'evidence' => $evidence]));

            return $targetId;
        });
    }

    /**
     * Three attempts. Laravel retries 40P01 and 40001 only; lock_timeout is 55P03 and must roll the whole command back.
     */
    private function transaction(Closure $callback): string
    {
        $last = null;
        for ($attempt = 1; $attempt <= 3; $attempt++) {
            try {
                return DB::transaction($callback);
            } catch (QueryException $error) {
                $state = (string) ($error->errorInfo[0] ?? '');
                $last = $error;
                if ($attempt === 3 || ! in_array($state, ['40P01', '55P03', '40001'], true)) {
                    throw $error;
                }
            }
        }

        throw $last instanceof QueryException ? $last : new \RuntimeException('Account merge did not commit.');
    }

    private function tenant(): TenantContext
    {
        $dependency = $this->tenant;

        return $dependency instanceof Closure ? $dependency() : ($dependency ?? app(TenantContext::class));
    }

    private function audit(): AuditPort
    {
        $dependency = $this->audit;

        return $dependency instanceof Closure ? $dependency() : ($dependency ?? app(AuditPort::class));
    }

    private function permissions(): AuthorizationEngine
    {
        $dependency = $this->permissions;

        return $dependency instanceof Closure ? $dependency() : ($dependency ?? app(AuthorizationEngine::class));
    }
}
