<?php

declare(strict_types=1);

namespace Moderation\Infrastructure\Clients\Identity;

use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\WireClient;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Moderation side of identity.principal.resolve: identity reads (global grants).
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
            throw new CapabilityUnavailable('moderation.identity.'.$purpose, 'identity', 'wire:'.$operation.'_unavailable');
        }

        return $data;
    }
}
