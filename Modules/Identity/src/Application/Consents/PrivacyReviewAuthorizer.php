<?php

declare(strict_types=1);

namespace Identity\Application\Consents;

use Identity\Contracts\PlatformModerationReader;
use Identity\Contracts\PrivacyReviewAuthority;
use Identity\Contracts\SchoolPermissionReader;
use Illuminate\Auth\Access\AuthorizationException;
use Platform\Contracts\TenantContext;

final readonly class PrivacyReviewAuthorizer implements PrivacyReviewAuthority
{
    public function __construct(private TenantContext $tenant, private SchoolPermissionReader $school,
        private PlatformModerationReader $platform) {}

    public function authorize(string $actorId, bool $platformOnly = false): string
    {
        if ($this->tenant->isPlatform()) {
            if ($this->platform->canReviewClubVetting(userId: $actorId)) {
                return 'platform_moderator';
            }
        } elseif (! $platformOnly) {
            $role = $this->school->roleFor(actorId: $actorId, permission: 'app.contingent.vetting.review');
            if ($role !== null) {
                return $role;
            }
        }

        throw new AuthorizationException('Privacy review is not allowed in this contour.');
    }
}
