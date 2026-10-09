<?php

declare(strict_types=1);

namespace Identity\Application\Users;

use App\Runtime\CompositionManifest;
use Closure;
use AzGuard\Contracts\PermissionResolverInterface;
use DomainException;
use Identity\Domain\Models\User;
use Identity\Infrastructure\Authorization\AdminPermission;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Edufy\Kernel\Audit\AuditPort;
use Edufy\Kernel\Audit\AuditRecord;
use Edufy\Kernel\Tenancy\TenantContext;

final readonly class MergeDuplicateAccounts
{
    // Union defaults prevent Container::build() from eagerly autowiring a remote port.
    public function __construct(
        private TenantContext|Closure|null $tenant = null,
        private AuditPort|Closure|null $audit = null,
        private PermissionResolverInterface|Closure|null $permissions = null,
    ) {}

    /** Confirmation is bound to the ordered source/target pair and human evidence. */
    public function merge(string $actorId, string $sourceId, string $targetId, string $confirmedPair, string $evidence): string
    {
        app(CompositionManifest::class)->requireCapability('identity.account_merge');

        if (! Str::isUuid($actorId) || ! Str::isUuid($sourceId) || ! Str::isUuid($targetId) || ! $this->tenant()->isPlatform() || $sourceId === $targetId || in_array($actorId, [$sourceId, $targetId], true)
            || $confirmedPair !== $sourceId.':'.$targetId || trim($evidence) === '') {
            throw new AuthorizationException('An explicit platform actor and confirmed duplicate pair are required.');
        }

        return DB::transaction(function () use ($actorId, $sourceId, $targetId, $evidence): string {
            // All merges serialize before discovering aliases; user-linked writes use FOR SHARE.
            DB::select("SELECT pg_advisory_xact_lock(hashtextextended('identity-account-merge', 0))");
            $rows = User::withTrashed()->whereIn('id', [$actorId, $sourceId, $targetId])
                ->orWhereIn('merged_into_id', [$sourceId, $targetId])->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $actor = $rows->get($actorId);
            if ($actor === null || $actor->deleted_at !== null || ! $actor->is_platform_admin || $actor->merged_into_id !== null) {
                throw new AuthorizationException('Account merge actor denied.');
            }
            $this->permissions()->forgetForUser(user: $actor, panelId: 'admin');
            if (! $this->permissions()->forUser(user: $actor, panelId: 'admin')->grants('admin.'.AdminPermission::AccountMerge->value)) {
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
            $source->forceFill(['merged_into_id' => $targetId, 'merged_at' => now(), 'remember_token' => null])->save();
            $this->audit()->write(new AuditRecord(action: 'identity.account.merged', actorId: $actorId,
                actorRole: 'platform_admin', panel: 'admin', objectType: 'user', objectId: $sourceId,
                scopeType: 'platform', payload: ['source_id' => $sourceId, 'target_id' => $targetId, 'evidence' => $evidence]));

            return $targetId;
        }, attempts: 3);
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

    private function permissions(): PermissionResolverInterface
    {
        $dependency = $this->permissions;

        return $dependency instanceof Closure ? $dependency() : ($dependency ?? app(PermissionResolverInterface::class));
    }
}
