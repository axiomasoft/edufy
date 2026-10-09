<?php

declare(strict_types=1);

namespace Identity\Application\Consents;

use App\Runtime\CompositionManifest;
use Closure;
use Identity\Contracts\PlatformModerationReader;
use Identity\Contracts\PrivacyReviewAuthority;
use Identity\Contracts\SchoolPermissionReader;
use Illuminate\Auth\Access\AuthorizationException;
use Edufy\Kernel\Tenancy\TenantContext;

final readonly class PrivacyReviewAuthorizer implements PrivacyReviewAuthority
{
    // Union defaults prevent Container::build() from eagerly autowiring a remote port.
    public function __construct(
        private TenantContext|Closure|null $tenant = null,
        private SchoolPermissionReader|Closure|null $school = null,
        private PlatformModerationReader|Closure|null $platform = null,
    ) {}

    public function authorize(string $actorId, bool $platformOnly = false): string
    {
        app(CompositionManifest::class)->requireCapability('identity.privacy_review');

        if ($this->tenant()->isPlatform()) {
            if ($this->platform()->canReviewClubVetting(userId: $actorId)) {
                return 'platform_moderator';
            }
        } elseif (! $platformOnly) {
            $role = $this->school()->roleFor(actorId: $actorId, permission: 'app.contingent.vetting.review');
            if ($role !== null) {
                return $role;
            }
        }

        throw new AuthorizationException('Privacy review is not allowed in this contour.');
    }
    private function tenant(): TenantContext
    {
        $dependency = $this->tenant;

        return $dependency instanceof Closure ? $dependency() : ($dependency ?? app(TenantContext::class));
    }

    private function school(): SchoolPermissionReader
    {
        $dependency = $this->school;

        return $dependency instanceof Closure ? $dependency() : ($dependency ?? app(SchoolPermissionReader::class));
    }

    private function platform(): PlatformModerationReader
    {
        $dependency = $this->platform;

        return $dependency instanceof Closure ? $dependency() : ($dependency ?? app(PlatformModerationReader::class));
    }
}
