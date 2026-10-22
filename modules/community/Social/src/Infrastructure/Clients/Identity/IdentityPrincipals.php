<?php

declare(strict_types=1);

namespace Social\Infrastructure\Clients\Identity;

use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\WireClient;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Community side of identity.principal.resolve: one batched read of principal facts.
 * Never called inside a DB transaction (no HTTP under SQL locks); an unclear answer fails closed.
 */
final readonly class IdentityPrincipals
{
    public function __construct(private WireClient $client) {}

    /**
     * Any identity read; the envelope is school-scoped when a school is named (consent reads), else platform. An unclear answer fails closed.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function call(string $operation, array $payload, string $purpose, ?string $schoolId = null): array
    {
        if (DB::transactionLevel() > 0) {
            throw new LogicException($operation.' must not be called inside a DB transaction.');
        }
        $result = $this->client->call($operation, $payload,
            new CallContext(CallContext::uuid(), CallContext::uuid(), ['type' => $schoolId === null ? 'platform' : 'school', 'owner' => 'identity', 'id' => $schoolId, 'purpose' => substr($operation, strlen('identity.'))]));
        $data = $result->data['result'] ?? null;
        if (! $result->ok() || $result->pending() || ! is_array($data)) {
            throw new CapabilityUnavailable('community.identity.'.$purpose, 'identity', 'wire:'.$operation.'_unavailable');
        }

        return $data;
    }

    /**
     * @return array{account_id: string, exists: bool, canonical_id: ?string, history_ids: list<string>, status: string,
     *     writable: bool, platform_administrator: bool, notifiable: bool, age: array{years: ?int, band: ?string, minor: ?bool}}
     */
    public function one(string $accountId, string $purpose): array
    {
        if (DB::transactionLevel() > 0) {
            throw new LogicException('identity.principal.resolve must not be called inside a DB transaction.');
        }
        $result = $this->client->call('identity.principal.resolve', ['account_ids' => [$accountId]],
            new CallContext(CallContext::uuid(), CallContext::uuid(), ['type' => 'platform', 'owner' => 'identity', 'id' => null, 'purpose' => 'principal.resolve']));
        $accounts = $result->data['result']['accounts'] ?? null;
        $row = is_array($accounts) && count($accounts) === 1 ? $accounts[0] : null;
        if (! $result->ok() || $result->pending() || ! is_array($row) || ($row['account_id'] ?? null) !== $accountId) {
            throw new CapabilityUnavailable('community.identity.'.$purpose, 'identity', 'wire:principal_unavailable');
        }

        return $row;
    }
}
