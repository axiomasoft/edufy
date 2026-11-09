<?php

declare(strict_types=1);

namespace Marketplace\Infrastructure\Clients\Identity;

use Marketplace\Application\Ports\Identity\PlatformModerationReader;

/** club_vetting.review over identity.global_grants.*; a failing source is CapabilityUnavailable (fail closed). */
final readonly class HttpPlatformModerationReader implements PlatformModerationReader
{
    private const string PERMISSION = 'club_vetting.review';

    public function __construct(private IdentityPrincipals $identity) {}

    public function canReviewClubVetting(string $userId): bool
    {
        return ($this->identity->call('identity.global_grants.evaluate', ['actor_id' => $userId, 'permission' => self::PERMISSION, 'panel_id' => null, 'context' => null], 'platform_moderation_reader.can_review_club_vetting')['allowed'] ?? false) === true;
    }

    public function actorIdsForClubVetting(): array
    {
        $ids = [];
        $after = null;
        do {
            $page = $this->identity->call('identity.global_grants.holders', ['permission' => self::PERMISSION, 'panel_id' => null, 'after_id' => $after, 'limit' => 500], 'platform_moderation_reader.actor_ids_for_club_vetting');
            array_push($ids, ...array_values(array_filter($page['actor_ids'] ?? [], is_string(...))));
            $after = is_string($page['next_after_id'] ?? null) ? $page['next_after_id'] : null;
        } while ($after !== null);

        return $ids;
    }
}
