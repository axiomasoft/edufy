<?php

declare(strict_types=1);

namespace Moderation\Infrastructure\Clients\Identity;

use Moderation\Application\Ports\Identity\PlatformModerationReader;

/** club_vetting.review over identity.global_grants.*; a failing source is CapabilityUnavailable (fail closed). */
final readonly class HttpPlatformModerationReader implements PlatformModerationReader
{
    private const string PERMISSION = 'club_vetting.review';

    public function __construct(private IdentityPrincipals $identity) {}

    public function canReviewClubVetting(string $userId): bool
    {
        return ($this->identity->call('identity.global_grants.evaluate', ['actor_id' => $userId, 'permission' => self::PERMISSION, 'panel_id' => null, 'context' => null], 'platform_moderation_reader.can_review_club_vetting', fresh: true)['allowed'] ?? false) === true;
    }
}
