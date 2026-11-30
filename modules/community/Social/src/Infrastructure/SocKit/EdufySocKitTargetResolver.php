<?php

declare(strict_types=1);

namespace Social\Infrastructure\SocKit;

use Illuminate\Support\Facades\DB;
use SocKit\Actors\Data\ActorContext;
use SocKit\Audience\Data\AudienceVerdict;
use SocKit\Support\Data\Revision;
use SocKit\Surfaces\Contracts\TargetResolver;
use SocKit\Surfaces\Data\SurfaceRef;
use SocKit\Surfaces\Data\TargetRef;
use SocKit\Surfaces\Data\TargetResolution;
use SocKit\Surfaces\Enums\TargetLifecycle;

final readonly class EdufySocKitTargetResolver implements TargetResolver
{
    public function __construct(private EdufySocKitAudiencePolicy $policy) {}

    public function resolve(ActorContext $actor, SurfaceRef $surface, TargetRef $target): TargetResolution
    {
        $row = null;
        if ($surface->host->equals($target->host) && $surface->incarnation->equals($target->incarnation)
            && $surface->host->type === 'school' && $surface->host->value === $actor->installation->id) {
            $row = DB::connection('community')->table('soc_surface_instances')->where([
                'installation' => $actor->installation->id, 'panel' => $surface->panel->value, 'kind' => $surface->kind->value,
                'host_type' => $surface->host->type, 'host_key' => $surface->host->value, 'incarnation' => $surface->incarnation->value,
            ])->first(['lifecycle', 'privacy_generation', 'revision']);
        }
        $admission = $row?->lifecycle === 'live' ? $this->policy->admit($actor, $surface) : AudienceVerdict::deny('audience.denied.outside_surface');

        return new TargetResolution($surface, $target, $actor->installation, $admission, $admission,
            $admission->canRead() ? TargetLifecycle::Live : TargetLifecycle::Unknown, new Revision((int) ($row->privacy_generation ?? 1)),
            (string) ($row->revision ?? 'unavailable'));
    }
}
