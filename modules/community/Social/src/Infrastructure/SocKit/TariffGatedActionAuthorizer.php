<?php

declare(strict_types=1);

namespace Social\Infrastructure\SocKit;

use Messenger\Contracts\CommunityEntitlementDecision;
use Messenger\Contracts\CommunityEntitlementsPort;
use SocKit\Audience\Contracts\ActionAuthorizer;
use SocKit\Audience\Data\ActionRequest;
use SocKit\Audience\Data\AuthorizationDecision;

final readonly class TariffGatedActionAuthorizer implements ActionAuthorizer
{
    public function __construct(private EdufySocKitRoleAuthorizer $inner, private CommunityEntitlementsPort $entitlements) {}

    public function decide(ActionRequest $request): AuthorizationDecision
    {
        $base = $this->inner->decide($request);
        if (! $base->isAllowed()) {
            return $base;
        }

        $surface = EdufySurfaceKindMap::privacyFloorKey($request->surface->kind);
        if ($surface === null) {
            return AuthorizationDecision::deny('privacy.unknown_surface');
        }

        $attribute = match ($request->action) {
            'groups.create', 'groups.policy' => 'clubs_enabled',
            // SocKit also uses posts.edit to publish drafts and omits the publication intent from ActionRequest.
            'posts.create', 'posts.edit', 'posts.publish' => $surface === 'school_public' ? 'showcase_promote_enabled' : null,
            default => null,
        };
        if ($attribute === null) {
            return $base;
        }

        $school = $request->surface->host->value;
        $actor = $request->actor->actor;
        if ($actor?->type !== 'account') {
            return AuthorizationDecision::deny(CommunityEntitlementDecision::REQUIRED);
        }

        $decision = $this->entitlements->checkMany($school, $actor->id, 'school:'.$school,
            $request->surface->kind->value, 'school_lesson')[CommunityEntitlementDecision::SOCIAL]
            ?? new CommunityEntitlementDecision('deny', CommunityEntitlementDecision::REQUIRED);

        return $decision->allows($attribute)
            ? $base
            : AuthorizationDecision::deny($decision->denialReason());
    }
}
