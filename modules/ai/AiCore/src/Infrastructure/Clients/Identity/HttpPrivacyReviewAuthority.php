<?php

declare(strict_types=1);

namespace AiCore\Infrastructure\Clients\Identity;

use AiCore\Application\Ports\Identity\PrivacyReviewAuthority;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\WireClient;
use Edufy\Wire\ErrorCode;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Str;

/** Current owner role facts; the acting AI entry point still authenticates its actor before an effect. */
final readonly class HttpPrivacyReviewAuthority implements PrivacyReviewAuthority
{
    public function __construct(private WireClient $client, private TenantContext $tenant) {}

    public function authorize(string $actorId, bool $platformOnly = false): string
    {
        if (! Str::isUuid($actorId)) {
            throw new AuthorizationException('Privacy review requires a valid actor.');
        }
        $scope = $this->tenant->key();
        if (! in_array($scope->type, ['school', 'platform'], true)) {
            throw $this->unavailable('unsupported_scope');
        }
        $result = $this->client->call('identity.global_grants.evaluate',
            ['actor_id' => $actorId, 'permission' => 'privacy_review.authorize', 'panel_id' => null, 'context' => ['platform_only' => $platformOnly]],
            new CallContext(CallContext::uuid(), CallContext::uuid(), ['type' => $scope->type, 'owner' => 'identity', 'id' => $scope->id, 'purpose' => 'global_grants.evaluate']));
        if (in_array($result->error, [ErrorCode::Forbidden, ErrorCode::Unauthenticated], true)) {
            throw new AuthorizationException('Privacy review is not allowed in this contour.');
        }
        $decision = $result->data['result'] ?? null;
        if (! $result->ok() || $result->pending() || ! is_array($decision) || ! is_bool($decision['allowed'] ?? null)) {
            throw $this->unavailable($result->error->value ?? 'contract_violation');
        }
        if ($decision['allowed'] !== true) {
            throw new AuthorizationException('Privacy review is not allowed in this contour.');
        }
        $role = $decision['basis'] ?? null;
        if (! is_string($role) || trim($role) === '') {
            throw $this->unavailable('invalid_role');
        }

        return $role;
    }

    private function unavailable(string $reason): CapabilityUnavailable
    {
        return new CapabilityUnavailable('ai.identity.privacy_review_authority.authorize', 'identity', 'wire:'.$reason);
    }
}
