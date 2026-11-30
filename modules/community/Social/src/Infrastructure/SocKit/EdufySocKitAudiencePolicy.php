<?php

declare(strict_types=1);

namespace Social\Infrastructure\SocKit;

use SocKit\Actors\Data\ActorContext;
use SocKit\Actors\Enums\ActorKind;
use SocKit\Audience\Contracts\ActionAuthorizer;
use SocKit\Audience\Contracts\SurfaceAudiencePolicy;
use SocKit\Audience\Data\ActionRequest;
use SocKit\Audience\Data\AudienceSpec;
use SocKit\Audience\Data\AudienceVerdict;
use SocKit\Audience\Data\AuthorizationDecision;
use SocKit\Audience\Enums\Scope;
use SocKit\Surfaces\Data\SurfaceRef;

final readonly class EdufySocKitAudiencePolicy implements SurfaceAudiencePolicy
{
    public function __construct(private ActionAuthorizer $roles, private EdufySocKitContourResolver $contours,
        private EdufySocKitGroupMembership $groups) {}

    public function admit(ActorContext $viewer, SurfaceRef $surface): AudienceVerdict
    {
        $action = $viewer->kind === ActorKind::Person ? 'sockit.surfaces.get' : 'sockit.events.deliver';

        return $this->roles->decide(new ActionRequest($viewer, $action, $surface))->isAllowed()
            ? AudienceVerdict::allow('audience.allowed.contour_live') : AudienceVerdict::deny('audience.denied.outside_surface');
    }

    public function contains(ActorContext $actor, SurfaceRef $surface, AudienceSpec $proposed): AuthorizationDecision
    {
        $key = EdufySurfaceKindMap::privacyFloorKey($surface->kind);
        $floor = config('social.floors.'.$key);
        $scope = $proposed->scope;
        if (! $this->admit($actor, $surface)->canWrite() || ! is_array($floor) || $scope === null
            || ! in_array($scope->value, $floor['allowed_scopes'], true)
            || $scope->isWiderThan(Scope::from($floor[$actor->isMinorForPolicy() ? 'minor_max_scope' : 'max_scope']))) {
            return AuthorizationDecision::deny('privacy.scope_denied');
        }
        $contained = match ($scope) {
            Scope::Public, Scope::Platform => true,
            Scope::Direct => count($proposed->actors) === 1 && $actor->sameActor($proposed->actors[0]),
            Scope::Group => $proposed->group !== null && $this->groups->isMember($actor, $proposed->group),
            Scope::Contour => in_array($proposed->contourLevel, $floor['contour_levels'], true)
                && $proposed->contour?->type === $proposed->contourLevel
                && ($proposed->contourLevel === 'school'
                    ? $proposed->contour->equals($surface->host)
                    : $proposed->contour->value === $this->contours->classFor($surface)),
        };

        return $contained ? AuthorizationDecision::allow('privacy.contained') : AuthorizationDecision::deny('privacy.outside_surface');
    }
}
