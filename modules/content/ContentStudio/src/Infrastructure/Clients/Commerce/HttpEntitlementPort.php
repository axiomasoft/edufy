<?php

declare(strict_types=1);

namespace ContentStudio\Infrastructure\Clients\Commerce;

use ContentStudio\Application\Ports\Commerce\EntitlementPort;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\WireClient;
use Illuminate\Support\Facades\DB;
use LogicException;

/** Current owner reads only. Neither an enabled agent nor the legacy credit string proves paid delivery authority. */
final readonly class HttpEntitlementPort implements EntitlementPort
{
    public function __construct(private WireClient $client, private TenantContext $tenant) {}

    public function isAgentEnabled(string $schoolId, string $agentCode): bool
    {
        if (trim($agentCode) === '') {
            throw new CapabilityUnavailable('commerce.entitlements.check', 'commerce', 'invalid_agent_code');
        }
        $enabled = $this->read('commerce.entitlements.check', $schoolId, ['school_id' => $schoolId, 'agent_code' => $agentCode]);
        if (! is_bool($enabled)) {
            throw new CapabilityUnavailable('commerce.entitlements.check', 'commerce', 'wire:contract_violation');
        }

        return $enabled;
    }

    public function creditGrant(string $schoolId): ?string
    {
        $grant = $this->read('commerce.entitlement_port.credit_grant', $schoolId, ['school_id' => $schoolId]);
        if ($grant !== null && ! is_string($grant)) {
            throw new CapabilityUnavailable('commerce.entitlement_port.credit_grant', 'commerce', 'wire:contract_violation');
        }

        return $grant;
    }

    /** @param array<string, string> $payload */
    private function read(string $operation, string $schoolId, array $payload): mixed
    {
        if ($this->tenant->key()->type !== 'school') {
            throw new LogicException('Commerce entitlement reads require the current school scope.');
        }
        TenantKey::assertColumn($this->tenant, $schoolId);
        if (DB::transactionLevel() !== 0) {
            throw new LogicException('Commerce entitlement IO requires no caller transaction.');
        }
        $result = $this->client->call($operation, $payload, new CallContext(
            operationId: CallContext::uuid(),
            correlationId: CallContext::uuid(),
            scope: ['type' => 'school', 'owner' => 'commerce', 'id' => $schoolId, 'purpose' => substr($operation, strlen('commerce.'))],
        ));
        if (! $result->ok() || $result->pending() || ! is_array($result->data) || ! array_key_exists('result', $result->data)) {
            throw new CapabilityUnavailable($operation, 'commerce', 'wire:'.($result->error?->value ?? 'incomplete_reply').':'.$result->outcome->value);
        }

        return $result->data['result'];
    }
}
