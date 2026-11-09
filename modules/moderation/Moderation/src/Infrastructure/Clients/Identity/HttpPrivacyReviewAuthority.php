<?php

declare(strict_types=1);

namespace Moderation\Infrastructure\Clients\Identity;

use Illuminate\Auth\Access\AuthorizationException;
use Moderation\Application\Ports\Identity\PrivacyReviewAuthority;

/** Privacy review right over identity.global_grants.evaluate; deny is an answer, an unclear one fails closed. */
final readonly class HttpPrivacyReviewAuthority implements PrivacyReviewAuthority
{
    public function __construct(private IdentityPrincipals $principals) {}

    public function authorize(string $actorId, bool $platformOnly = false): string
    {
        $decision = $this->principals->call('identity.global_grants.evaluate',
            ['actor_id' => $actorId, 'permission' => 'privacy_review.authorize', 'panel_id' => null, 'context' => ['platform_only' => $platformOnly]],
            'privacy_review_authority.authorize');
        if (($decision['allowed'] ?? null) !== true || ! is_string($decision['basis'] ?? null)) {
            throw new AuthorizationException('Privacy review is not authorized.');
        }

        return $decision['basis'];
    }
}
