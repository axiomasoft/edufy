<?php

declare(strict_types=1);

namespace Social\Application\Privacy;

use Edufy\Runtime\Composition\RuntimeOwnerAdmission;
use Social\Contracts\PrivacyDescriptor;
use Social\Contracts\SocialScope;
use Social\Contracts\SocialSurface;
use Social\Domain\Enums\AgeBand;

final readonly class ScopeProjector
{
    public function __construct(private FloorMatrix|false|null $floors = null) {}

    public function project(
        SocialSurface $surface,
        AgeBand $ageBand,
        ?SocialScope $requestedScope = null,
        ?string $contourLevel = null,
        ?string $groupId = null,
        ?PolicyFloor $schoolFloor = null,
    ): PrivacyDescriptor {
        $floor = $schoolFloor ?? RuntimeOwnerAdmission::resolveCollaborator($this->floors, FloorMatrix::class)->platformFloor(surface: $surface);
        $effectiveScope = $requestedScope ?? ($ageBand->isMinor() ? $floor->minorDefaultScope : $floor->defaultScope);

        if ($ageBand->isMinor()) {
            $effectiveScope = $this->clamp(scope: $effectiveScope, ceiling: $floor->minorMaxScope);
        }

        $effectiveScope = $this->clamp(scope: $effectiveScope, ceiling: $floor->maxScope);

        if (! in_array($effectiveScope->value, $floor->allowedScopes, true)) {
            $effectiveScope = SocialScope::from($floor->allowedScopes[0]);
        }

        return new PrivacyDescriptor(
            scope: $effectiveScope,
            allowedScopes: $floor->allowedScopes,
            defaultScope: $floor->defaultScope,
            maxScope: $floor->maxScope,
            minorMaxScope: $floor->minorMaxScope,
            minorDefaultScope: $floor->minorDefaultScope,
            contourLevels: $floor->contourLevels,
            contourLevel: $effectiveScope === SocialScope::Contour ? $contourLevel : null,
            groupId: $effectiveScope === SocialScope::Group ? $groupId : null,
        );
    }

    private function clamp(SocialScope $scope, SocialScope $ceiling): SocialScope
    {
        return $scope->rank() <= $ceiling->rank() ? $scope : $ceiling;
    }
}
