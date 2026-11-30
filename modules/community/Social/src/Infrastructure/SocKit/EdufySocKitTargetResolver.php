<?php

declare(strict_types=1);

namespace Social\Infrastructure\SocKit;

use SocKit\Actors\Data\ActorContext;
use SocKit\Audience\Data\AudienceVerdict;
use SocKit\Audience\Data\AuthorizationDecision;
use SocKit\Operations\Data\OperationHandle;
use SocKit\Support\Data\Revision;
use SocKit\Surfaces\Contracts\TargetResolver;
use SocKit\Surfaces\Contracts\TargetWriteFence;
use SocKit\Surfaces\Data\SurfaceRef;
use SocKit\Surfaces\Data\TargetRef;
use SocKit\Surfaces\Data\TargetResolution;
use SocKit\Surfaces\Enums\TargetLifecycle;

final readonly class EdufySocKitTargetResolver implements TargetResolver, TargetWriteFence
{
    public function __construct(private EdufySocKitAudiencePolicy $policy, private EdufySocKitSurfaceFence $surfaceFence) {}

    public function resolve(ActorContext $actor, SurfaceRef $surface, TargetRef $target): TargetResolution
    {
        $row = $surface->host->equals($target->host) && $surface->incarnation->equals($target->incarnation)
            ? $this->surfaceFence->row($actor, $surface) : null;
        $admission = $row?->lifecycle === 'live' ? $this->policy->admit($actor, $surface) : AudienceVerdict::deny('audience.denied.outside_surface');

        return new TargetResolution($surface, $target, $actor->installation, $admission, $admission,
            $admission->canRead() ? TargetLifecycle::Live : TargetLifecycle::Unknown, new Revision((int) ($row->privacy_generation ?? 1)),
            $row === null ? 'unavailable' : $this->generation($row, $actor));
    }

    public function recheck(OperationHandle $handle, TargetResolution $resolved): AuthorizationDecision
    {
        $surface = $handle->surface;
        if ($handle->panel->storage->connection !== 'community' || ! $surface->equals($resolved->surface)
            || ! $handle->actor->installation->equals($resolved->installation) || ! $surface->host->equals($resolved->target->host)
            || ! $surface->incarnation->equals($resolved->target->incarnation) || $resolved->lifecycle !== TargetLifecycle::Live
            || ! $resolved->read->canRead() || ! $resolved->write->canWrite()) {
            return AuthorizationDecision::deny('target.write_denied');
        }
        $row = $this->surfaceFence->row($handle->actor, $surface, lock: true);
        if ($row === null) {
            return AuthorizationDecision::unknown('target.surface_unavailable');
        }
        if ($row->lifecycle !== 'live') {
            return AuthorizationDecision::deny('target.inactive');
        }
        if ($this->generation($row, $handle->actor) !== $resolved->generation || (int) $row->privacy_generation !== $resolved->privacyRevision->value) {
            return AuthorizationDecision::unknown('target.snapshot_changed');
        }

        return AuthorizationDecision::allow('target.current');
    }

    private function generation(object $row, ActorContext $actor): string
    {
        return hash('sha256', json_encode([$actor, $row->id, $row->source_generation, $row->revision], JSON_THROW_ON_ERROR));
    }
}
