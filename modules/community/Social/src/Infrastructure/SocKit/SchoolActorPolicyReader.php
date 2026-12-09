<?php

declare(strict_types=1);

namespace Social\Infrastructure\SocKit;

use Social\Application\Ports\School\SchoolMembershipReader;
use Social\Infrastructure\Clients\Identity\IdentityPrincipals;
use SocKit\Actors\Contracts\TenantResolver;
use SocKit\Actors\Enums\ActorKind;
use SocKit\Audience\Data\ActionRequest;

final readonly class SchoolActorPolicyReader implements EdufySocialActorPolicyReader
{
    public function __construct(private TenantResolver $tenant, private EdufySocKitContourResolver $contours) {}

    public function resolve(ActionRequest $request): EdufySocialActorPolicySnapshot
    {
        $actor = $request->actor;
        $school = $this->tenant->current()->id;
        $surface = $request->surface;
        if ($school !== $surface->host->value || $school !== $actor->installation->id) {
            return new EdufySocialActorPolicySnapshot(false, false, null, null, []);
        }
        if ($actor->kind === ActorKind::Service || $actor->kind === ActorKind::System) {
            return new EdufySocialActorPolicySnapshot($actor->actor?->type === $actor->kind->value && $actor->actor->id === 'community.relay', false, null, null, []);
        }
        if ($actor->actor?->type !== 'account') {
            return new EdufySocialActorPolicySnapshot(false, false, null, null, []);
        }
        SocKitWireBoundary::outsideTransaction();
        $id = $actor->actor->id;
        $member = app(SchoolMembershipReader::class)->inSchool($id, $school);
        if (in_array('ai_agent', $member->positions, true)) {
            return new EdufySocialActorPolicySnapshot(false, false, null, null, []);
        }
        $roles = [];
        foreach ($member->positions as $position) {
            $role = match ($position) {
                'admin', 'school_admin' => 'school_admin',
                'director', 'school_director' => 'school_director',
                'teacher', 'curator', 'moderator' => $position,
                default => null,
            };
            if ($role !== null) {
                $roles[] = $role;
            }
        }
        if ($member->student) {
            $roles[] = 'student';
        }
        if ($member->parent) {
            $roles[] = 'parent';
        }
        $principal = app(IdentityPrincipals::class)->one($id, 'social.roles');
        if (! $member->hasMembership() || ($principal['exists'] ?? null) !== true || ($principal['writable'] ?? null) !== true) {
            return new EdufySocialActorPolicySnapshot(false, false, null, null, []);
        }
        if (($principal['platform_administrator'] ?? null) === true) {
            $roles[] = 'platform_admin';
        }
        $level = match ($surface->kind->value) {
            'edufy.class-community' => 'class',
            'edufy.tenant-default', 'edufy.school-community' => 'school',
            default => null,
        };
        $inContour = $level === 'school' && $member->hasMembership();
        if ($level === 'class') {
            $class = $this->contours->classFor($surface);
            $inContour = $class !== null && $this->contours->inClass($id, $class);
        }

        return new EdufySocialActorPolicySnapshot($member->hasMembership(), $inContour, $level, null, $roles);
    }
}
