<?php

declare(strict_types=1);

namespace AiCore\Infrastructure\Clients\Commerce;

use AiCore\Application\Ports\Commerce\EntitlementPort;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\WireClient;
use Illuminate\Support\Str;

/** Current Commerce decision; local agent defaults never grant a paid entitlement. */
final readonly class HttpAgentEntitlements implements EntitlementPort
{
    public function __construct(private WireClient $client, private TenantContext $tenant) {}

    public function isAgentEnabled(string $schoolId, string $agentCode): bool
    {
        TenantKey::assertColumn($this->tenant, $schoolId);
        if (! Str::isUuid($schoolId) || trim($agentCode) === '') {
            throw $this->unavailable('invalid_subject');
        }
        $result = $this->client->call('commerce.entitlements.check', ['school_id' => $schoolId, 'agent_code' => $agentCode],
            new CallContext(CallContext::uuid(), CallContext::uuid(), ['type' => 'school', 'owner' => 'commerce', 'id' => $schoolId, 'purpose' => 'entitlements.check']));
        $enabled = $result->data['result'] ?? null;
        if (! $result->ok() || $result->pending() || ! is_bool($enabled)) {
            throw $this->unavailable($result->error?->value ?? 'invalid_decision');
        }

        return $enabled;
    }

    private function unavailable(string $reason): CapabilityUnavailable
    {
        return new CapabilityUnavailable('ai.commerce.entitlement_port.isAgentEnabled', 'commerce', 'wire:'.$reason);
    }
}
