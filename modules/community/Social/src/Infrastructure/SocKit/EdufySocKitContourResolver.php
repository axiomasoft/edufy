<?php

declare(strict_types=1);

namespace Social\Infrastructure\SocKit;

use Illuminate\Support\Str;
use Social\Application\Ports\School\SchoolAudience;
use Social\Application\Ports\School\SchoolMembershipReader;
use Social\Application\Resolvers\ContourResolver as SchoolContours;
use Social\Domain\Models\ClassSurface;
use SocKit\Actors\Contracts\TenantResolver;
use SocKit\Actors\Data\ActorContext;
use SocKit\Audience\Contracts\ContourResolver;
use SocKit\Audience\Enums\ContourMembership;
use SocKit\Support\Data\HostEntityRef;
use SocKit\Surfaces\Data\SurfaceRef;

final readonly class EdufySocKitContourResolver implements ContourResolver
{
    public function __construct(private TenantResolver $tenant) {}

    public function classFor(SurfaceRef $surface): ?string
    {
        // An owner-provisioned binding identifies the class for this school surface incarnation.
        $class = config("social.class_bindings.{$surface->host->value}.{$surface->incarnation->value}");

        return is_string($class) && Str::isUuid($class) ? $class : null;
    }

    public function inClass(string $account, string $class): bool
    {
        SocKitWireBoundary::outsideTransaction();
        $school = $this->tenant->current()->id;
        $facts = app(SchoolAudience::class)->classArchiveFacts($class);

        return ($facts['school_id'] ?? null) === $school && ($facts['year_is_current'] ?? null) === true
            && ! ClassSurface::query()->where('school_id', $school)->where('class_id', $class)->whereNotNull('archived_at')->exists()
            && in_array($account, app(SchoolContours::class)->classAudience($class, false), true);
    }

    public function membership(ActorContext $actor, string $level, HostEntityRef $contour): ContourMembership
    {
        SocKitWireBoundary::outsideTransaction();
        $school = $this->tenant->current()->id;
        if ($actor->installation->id !== $school || $actor->actor?->type !== 'account' || $contour->type !== $level) {
            return ContourMembership::None;
        }
        $member = match ($level) {
            'school' => $contour->value === $school && app(SchoolMembershipReader::class)->inSchool($actor->actor->id, $school)->hasMembership(),
            'class' => $this->inClass($actor->actor->id, $contour->value),
            default => false,
        };

        return $member ? ContourMembership::Live : ContourMembership::None;
    }

    public function enclosing(HostEntityRef $contour, string $level): ?HostEntityRef
    {
        if ($contour->type !== 'class' || $level !== 'school') {
            return null;
        }
        SocKitWireBoundary::outsideTransaction();
        $school = $this->tenant->current()->id;
        $facts = app(SchoolAudience::class)->classArchiveFacts($contour->value);

        return $facts['school_id'] === $school ? new HostEntityRef('school', $school) : null;
    }
}
