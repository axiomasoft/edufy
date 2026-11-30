<?php

declare(strict_types=1);

namespace Social\Infrastructure\SocKit;

use SocKit\Actors\Enums\ActorKind;
use SocKit\Actors\Enums\ContextProvenance;
use SocKit\Audience\Contracts\ActionAuthorizer;
use SocKit\Audience\Data\ActionRequest;
use SocKit\Audience\Data\AuthorizationDecision;

final class EdufySocKitRoleAuthorizer implements ActionAuthorizer
{
    private const array SCOPE_RANKS = [
        'direct' => 1,
        'group' => 2,
        'contour' => 3,
        'platform' => 4,
        'public' => 5,
    ];

    private const array MEMBER_ROLES = [
        'student',
        'parent',
        'teacher',
        'curator',
        'moderator',
        'school_admin',
        'school_director',
        'platform_admin',
    ];

    private const array GROUP_ADMIN_ROLES = [
        'teacher',
        'curator',
        'moderator',
        'school_admin',
        'school_director',
        'platform_admin',
    ];

    private const array MODERATION_ROLES = [
        'moderator',
        'school_admin',
        'school_director',
        'platform_admin',
    ];

    private const array READ_ACTIONS = [
        'posts.read',
        'groups.read',
        'reactions.read',
        'reactions.counts',
        'reactions.summary',
        'sockit.surfaces.get',
    ];

    private const array WRITE_ACTIONS = [
        'posts.create',
        'posts.edit',
        'posts.publish',
        'posts.delete',
        'posts.audience',
        'reactions.add',
        'reactions.remove',
        'groups.join',
        'groups.leave',
    ];

    private const array GROUP_ADMIN_ACTIONS = [
        'groups.create',
        'groups.policy',
        'groups.approve',
        'groups.invite',
        'groups.add_member',
        'groups.remove_member',
    ];

    private const array MODERATION_ACTIONS = [
        'posts.hold',
        'posts.reject',
        'posts.hide',
        'posts.restore',
        'reactions.rebuild',
        'sockit.surfaces.create',
        'sockit.surfaces.archive',
        'sockit.surfaces.resume',
        'sockit.surfaces.delete',
    ];

    public function __construct(
        private readonly EdufySocialActorPolicyReader $actorPolicy,
    ) {}

    public function decide(ActionRequest $request): AuthorizationDecision
    {
        try {
            return $this->authorize($request);
        } catch (\Throwable) {
            return AuthorizationDecision::deny('roles.authority_unavailable');
        }
    }

    private function authorize(ActionRequest $request): AuthorizationDecision
    {
        $surfaceFloorKey = EdufySurfaceKindMap::privacyFloorKey($request->surface->kind);
        $floor = $surfaceFloorKey !== null ? config('social.floors.'.$surfaceFloorKey) : null;
        if (! is_array($floor)) {
            return AuthorizationDecision::deny('privacy.unknown_surface');
        }

        if ($request->surface->panel->value !== 'edufy.social' || $request->surface->host->type !== 'school'
            || $request->actor->installation->id !== $request->surface->host->value) {
            return AuthorizationDecision::deny('contour.foreign_school_denied');
        }

        if ($request->actor->actor?->type === 'ai_agent') {
            return AuthorizationDecision::deny('actor.ai_agent_forbidden');
        }

        if ($request->actor->kind === ActorKind::Anonymous || $request->actor->actor === null) {
            return AuthorizationDecision::deny('actor.unauthenticated');
        }

        if ($request->action === 'sockit.events.deliver') {
            $isRelayWorker = $request->actor->provenance === ContextProvenance::Worker
                && in_array($request->actor->kind, [ActorKind::Service, ActorKind::System], true);
            if (! $isRelayWorker) {
                return AuthorizationDecision::deny('roles.worker_delivery_required');
            }

            $workerSnapshot = $this->actorPolicy->resolve($request);
            if (! $workerSnapshot->belongsToTargetSchool) {
                return AuthorizationDecision::deny('contour.foreign_school_denied');
            }

            return AuthorizationDecision::allow('roles.outbox_worker_delivery_allowed');
        }

        if ($request->actor->kind !== ActorKind::Person) {
            return AuthorizationDecision::deny('roles.person_required');
        }

        $snapshot = $this->actorPolicy->resolve($request);

        if (! $snapshot->belongsToTargetSchool) {
            return AuthorizationDecision::deny('contour.foreign_school_denied');
        }

        if ($floor['contour_levels'] !== []) {
            if (
                ! $snapshot->belongsToTargetContour
                || $snapshot->contourLevel === null
                || ! in_array($snapshot->contourLevel, $floor['contour_levels'], true)
            ) {
                return AuthorizationDecision::deny('contour.foreign_or_mismatched_contour');
            }
        }

        $isMinor = $request->actor->isMinorForPolicy();
        $effectiveScope = $snapshot->requestedScope ?? ($isMinor ? $floor['minor_default_scope'] : $floor['default_scope']);

        $effectiveRank = self::SCOPE_RANKS[$effectiveScope] ?? null;
        $maxRank = self::SCOPE_RANKS[$floor['max_scope']] ?? null;
        $minorMaxRank = self::SCOPE_RANKS[$floor['minor_max_scope']] ?? null;
        if ($effectiveRank === null || $maxRank === null || $minorMaxRank === null) {
            return AuthorizationDecision::deny('privacy.invalid_floor_configuration');
        }

        if ($isMinor && $effectiveRank > $minorMaxRank) {
            return AuthorizationDecision::deny('privacy.minor_max_scope_exceeded');
        }

        if (! in_array($effectiveScope, $floor['allowed_scopes'], true)) {
            return AuthorizationDecision::deny(
                $isMinor ? 'privacy.minor_surface_scope_denied' : 'privacy.scope_not_allowed_for_surface',
            );
        }

        if ($effectiveRank > $maxRank) {
            return AuthorizationDecision::deny('privacy.max_scope_exceeded');
        }

        if ($snapshot->roles === []) {
            return AuthorizationDecision::deny('roles.unknown_action_denied');
        }

        $action = $request->action;

        if (in_array($action, self::READ_ACTIONS, true)) {
            return $this->hasAnyRole($snapshot->roles, self::MEMBER_ROLES)
                ? AuthorizationDecision::allow('roles.read_allowed')
                : AuthorizationDecision::deny('roles.read_role_required');
        }

        if (in_array($action, self::WRITE_ACTIONS, true)) {
            if ($surfaceFloorKey === 'platform_announcements') {
                return $this->hasAnyRole($snapshot->roles, ['platform_admin'])
                    ? AuthorizationDecision::allow('roles.platform_write_allowed')
                    : AuthorizationDecision::deny('roles.platform_admin_required');
            }

            if ($surfaceFloorKey === 'school_public') {
                return $this->hasAnyRole($snapshot->roles, self::MODERATION_ROLES)
                    ? AuthorizationDecision::allow('roles.school_public_write_allowed')
                    : AuthorizationDecision::deny('roles.school_staff_required');
            }

            return $this->hasAnyRole($snapshot->roles, self::MEMBER_ROLES)
                ? AuthorizationDecision::allow('roles.write_allowed')
                : AuthorizationDecision::deny('roles.write_role_required');
        }

        if (in_array($action, self::GROUP_ADMIN_ACTIONS, true)) {
            return $this->hasAnyRole($snapshot->roles, self::GROUP_ADMIN_ROLES)
                ? AuthorizationDecision::allow('roles.group_admin_allowed')
                : AuthorizationDecision::deny('roles.group_admin_required');
        }

        if (in_array($action, self::MODERATION_ACTIONS, true)) {
            return $this->hasAnyRole($snapshot->roles, self::MODERATION_ROLES)
                ? AuthorizationDecision::allow('roles.moderation_allowed')
                : AuthorizationDecision::deny('roles.moderation_role_required');
        }

        return AuthorizationDecision::deny('roles.unknown_action_denied');
    }

    private function hasAnyRole(array $roles, array $required): bool
    {
        return array_intersect($roles, $required) !== [];
    }
}
