<?php

declare(strict_types=1);

namespace Files\Infrastructure\Vaulter\Gating;

use Edufy\Wire\Client\CallContext as WireCallContext;
use Edufy\Wire\Client\WireClient;
use Vaulter\Ai\Core\Exceptions\OfficeException;

final class TenantFeatureEntitlementPort
{
    private array $cache = [];

    public function __construct(
        private readonly ?WireClient $commerceWireClient,
    ) {}

    /**
     * @param  list<string>  $featureKeys
     * @param  list<string>  $serviceContexts
     * @return array<string, array{allowed: bool, outcome: 'allow'|'deny', evaluated_attributes: array<string, mixed>}>
     */
    public function checkMany(
        string $tenantId,
        string $actorRef,
        array $featureKeys,
        array $serviceContexts = ['school_lesson'],
        string $purpose = 'entitlements.check_many',
        bool $throwOnUnavailable = false,
    ): array {
        $deniedAll = [];
        foreach ($featureKeys as $key) {
            $deniedAll[$key] = ['allowed' => false, 'outcome' => 'deny', 'evaluated_attributes' => []];
        }

        if ($tenantId === '' || $featureKeys === []) {
            return $deniedAll;
        }

        $normalizedActorRef = TariffGatedCollaborationProtocolDriver::normalizeActorRef($actorRef);

        $cacheKey = json_encode([$tenantId, $normalizedActorRef, $serviceContexts], JSON_THROW_ON_ERROR);
        $cached = $this->cache[$cacheKey] ?? [];
        $missing = array_values(array_diff($featureKeys, array_keys($cached)));
        if ($missing === []) {
            return array_intersect_key($cached, $deniedAll);
        }

        $opId = WireCallContext::uuid();
        try {
            $result = $this->commerceWireClient?->call(
                operationId: 'commerce.entitlements.check_many',
                payload: [
                    'actor_ref' => $normalizedActorRef,
                    'beneficiary_ref' => 'school:'.$tenantId,
                    'service_contexts' => array_values($serviceContexts),
                    'feature_keys' => $missing,
                    'include_wallets' => false,
                ],
                context: new WireCallContext(
                    operationId: $opId,
                    correlationId: $opId,
                    scope: [
                        'type' => 'school',
                        'owner' => 'commerce',
                        'id' => $tenantId,
                        'purpose' => $purpose,
                    ],
                ),
            );
        } catch (\RuntimeException|\InvalidArgumentException) {
            $result = null;
        }

        if ($result === null || ! $result->ok() || $result->pending() || ! is_array($result->data)) {
            if ($throwOnUnavailable) {
                throw OfficeException::temporarilyUnavailable('commerce.entitlements_unavailable');
            }

            return $deniedAll;
        }

        $features = $result->data['result']['features'] ?? null;
        if (! is_array($features)) {
            if ($throwOnUnavailable) {
                throw OfficeException::temporarilyUnavailable('commerce.entitlements_unavailable');
            }

            return $deniedAll;
        }

        $out = array_intersect_key($cached, $deniedAll) + $deniedAll;
        foreach ($missing as $key) {
            $entry = $features[$key] ?? null;
            $outcome = $entry['outcome'] ?? null;
            if (! in_array($outcome, ['allow', 'deny'], true)) {
                if ($throwOnUnavailable) {
                    throw OfficeException::temporarilyUnavailable('commerce.entitlements_unavailable');
                }

                continue;
            }
            $out[$key] = $this->cache[$cacheKey][$key] = [
                'allowed' => $outcome === 'allow',
                'outcome' => $outcome,
                'evaluated_attributes' => is_array($entry['evaluated_attributes'] ?? null) ? $entry['evaluated_attributes'] : [],
            ];
        }

        return $out;
    }
}
