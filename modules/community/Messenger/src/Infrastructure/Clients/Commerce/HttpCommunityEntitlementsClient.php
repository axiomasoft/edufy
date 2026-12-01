<?php

declare(strict_types=1);

namespace Messenger\Infrastructure\Clients\Commerce;

use Closure;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\WireClient;
use Edufy\Wire\WireConfigurationError;
use Illuminate\Cache\CacheManager;
use Illuminate\Database\DatabaseManager;
use Illuminate\Http\Request;
use Messenger\Contracts\CommunityEntitlementDecision;
use Messenger\Contracts\CommunityEntitlementsPort;
use RuntimeException;

final readonly class HttpCommunityEntitlementsClient implements CommunityEntitlementsPort
{
    private const array FEATURES = [CommunityEntitlementDecision::MESSENGER, CommunityEntitlementDecision::SOCIAL];

    /** @param Closure(): ?WireClient $commerce */
    public function __construct(private Closure $commerce, private CacheManager $cache, private DatabaseManager $database, private Request $request) {}

    public function checkMany(string $tenantId, string $actorId, string $beneficiary, string $surfaceKind, string $serviceContext): array
    {
        foreach ($this->database->getConnections() as $connection) {
            if ($connection->transactionLevel() > 0) {
                return $this->deny(CommunityEntitlementDecision::UNAVAILABLE);
            }
        }

        // The actor has already been admitted by the caller. Commerce separately validates its audience credential.
        $credential = $this->request->headers->get('X-Commerce-Actor-Credential');
        $key = 'entitlements:'.implode(':', array_map(rawurlencode(...), [$tenantId, $actorId, $beneficiary, $surfaceKind, $serviceContext]));
        try {
            $cached = $this->cache->store('redis')->get($key);
        } catch (RuntimeException) {
            $cached = null;
        }
        if (is_array($cached)) {
            return $this->decisions($cached);
        }

        try {
            $wire = ($this->commerce)();
            $reply = $wire?->call('commerce.entitlements.check_many', [
                'actor_ref' => 'user:'.$actorId,
                'beneficiary_ref' => $beneficiary,
                'school_id' => $tenantId,
                'service_contexts' => [$serviceContext],
                'feature_keys' => self::FEATURES,
                'include_wallets' => false,
            ], new CallContext(CallContext::uuid(), CallContext::uuid(), [
                'type' => 'school', 'owner' => 'commerce', 'id' => $tenantId, 'purpose' => 'entitlements.check_many',
            ], actorCredential: $credential));
        } catch (RuntimeException|WireConfigurationError) {
            return $this->deny(CommunityEntitlementDecision::UNAVAILABLE);
        }

        if ($reply === null || ! $reply->ok() || $reply->pending()) {
            return $this->deny($reply?->httpStatus === 403
                ? CommunityEntitlementDecision::REQUIRED : CommunityEntitlementDecision::UNAVAILABLE);
        }

        $features = $reply->data['result']['features'];
        try {
            $this->cache->store('redis')->put($key, $features, 30);
        } catch (RuntimeException) {
            // Redis is an optimization. The owner response still governs this request.
        }

        return $this->decisions($features);
    }

    private function decisions(array $features): array
    {
        $decisions = $this->deny(CommunityEntitlementDecision::REQUIRED);
        foreach (self::FEATURES as $key) {
            $feature = $features[$key] ?? null;
            if (is_array($feature) && in_array($feature['outcome'] ?? null, ['allow', 'deny'], true)
                && is_string($feature['reason'] ?? null) && is_array($feature['evaluated_attributes'] ?? null)
                && (! isset($feature['meter_policy_ref']) || is_string($feature['meter_policy_ref']))) {
                $decisions[$key] = new CommunityEntitlementDecision(
                    $feature['outcome'], $feature['reason'], $feature['evaluated_attributes'], $feature['meter_policy_ref'] ?? null,
                );
            }
        }

        return $decisions;
    }

    private function deny(string $reason): array
    {
        return array_fill_keys(self::FEATURES, new CommunityEntitlementDecision('deny', $reason));
    }
}
