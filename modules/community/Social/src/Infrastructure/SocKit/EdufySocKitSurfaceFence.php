<?php

declare(strict_types=1);

namespace Social\Infrastructure\SocKit;

use Edufy\Kernel\Tenancy\TenantContextResolver;
use Illuminate\Support\Facades\DB;
use SocKit\Actors\Data\ActorContext;
use SocKit\Audience\Data\AuthorizationDecision;
use SocKit\Audience\Enums\AuthorizationStatus;
use SocKit\Audience\Exceptions\AuthorizationDeniedException;
use SocKit\Groups\Data\MembershipActivation;
use SocKit\Groups\Data\MembershipCommand;
use SocKit\Operations\Data\MutationRequest;
use SocKit\Operations\Data\OperationHandle;
use SocKit\Surfaces\Data\SurfaceRef;

/** Community serializes writes against the surface lifecycle and its source and privacy generations. */
final readonly class EdufySocKitSurfaceFence
{
    public function __construct(private TenantContextResolver $tenant) {}

    public function row(ActorContext $actor, SurfaceRef $surface, bool $lock = false): ?object
    {
        $school = $this->tenant->currentOrNull();
        if ($school?->type !== 'school' || $school->id !== $actor->installation->id
            || $surface->panel->value !== 'edufy.social' || $surface->host->type !== 'school' || $surface->host->value !== $school->id) {
            return null;
        }

        $db = DB::connection('community');
        if ($lock && $db->transactionLevel() === 0) {
            return null;
        }
        $query = $db->table('soc_surface_instances')->where([
            'installation' => $school->id, 'panel' => $surface->panel->value, 'kind' => $surface->kind->value,
            'host_type' => $surface->host->type, 'host_key' => $surface->host->value, 'incarnation' => $surface->incarnation->value,
        ]);
        if ($lock) {
            $query->lockForUpdate();
        }

        return $query->first(['id', 'lifecycle', 'revision', 'privacy_generation', 'source_generation']);
    }

    public function capture(OperationHandle $handle, MutationRequest|MembershipCommand|MembershipActivation $request): string
    {
        SocKitWireBoundary::outsideTransaction();
        $row = $this->row($handle->actor, $handle->surface);
        if ($row?->lifecycle !== 'live') {
            throw new AuthorizationDeniedException(AuthorizationStatus::Unknown, 'authority.live_surface_required');
        }

        return $this->generation($row, $handle, $request);
    }

    public function recheck(OperationHandle $handle, MutationRequest|MembershipCommand|MembershipActivation $request, string $generation): AuthorizationDecision
    {
        if ($handle->panel->storage->connection !== 'community') {
            return AuthorizationDecision::unknown('authority.owner_mismatch');
        }
        $row = $this->row($handle->actor, $handle->surface, lock: true);
        if ($row === null) {
            return AuthorizationDecision::unknown('authority.surface_unavailable');
        }
        if ($row->lifecycle !== 'live') {
            return AuthorizationDecision::deny('authority.surface_inactive');
        }

        return $generation === $this->generation($row, $handle, $request)
            ? AuthorizationDecision::allow('authority.surface_current')
            : AuthorizationDecision::unknown('authority.snapshot_changed');
    }

    private function generation(object $row, OperationHandle $handle, MutationRequest|MembershipCommand|MembershipActivation $request): string
    {
        // Bind the sampled row and its generations to the complete immutable actor and command.
        return hash('sha256', json_encode([$row, $handle->surface, $handle->actor, $request::class, $request], JSON_THROW_ON_ERROR));
    }
}
