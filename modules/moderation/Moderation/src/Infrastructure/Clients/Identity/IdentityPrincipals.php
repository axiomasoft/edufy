<?php

declare(strict_types=1);

namespace Moderation\Infrastructure\Clients\Identity;

use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\WireClient;
use Illuminate\Support\Facades\DB;

/**
 * Moderation side of identity.principal.resolve: identity reads (global grants).
 * Never called inside a DB transaction (no HTTP under SQL locks); an unclear answer fails closed.
 */
final class IdentityPrincipals
{
    /** @var array<string, array<string, mixed>> Query answers already read in this request/job (bound scoped). */
    private array $answers = [];

    public function __construct(private readonly WireClient $client) {}

    /**
     * Any identity read; the envelope is school-scoped when a school is named (consent reads), else platform. An unclear answer fails closed.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function call(string $operation, array $payload, string $purpose, ?string $schoolId = null, bool $fresh = false): array
    {
        $key = hash('sha256', $operation."\0".json_encode([$payload, func_get_args()[3] ?? null]));
        if (! $fresh && isset($this->answers[$key])) {
            return $this->answers[$key];
        }
        if (DB::transactionLevel() > 0) {
            // Not pre-fetched before the transaction: fail closed, never HTTP under SQL locks (D-22).
            throw new CapabilityUnavailable('moderation.identity.'.$purpose, 'identity', 'prefetch_missing');
        }
        $result = $this->client->call($operation, $payload,
            new CallContext(CallContext::uuid(), CallContext::uuid(), ['type' => $schoolId === null ? 'platform' : 'school', 'owner' => 'identity', 'id' => $schoolId, 'purpose' => substr($operation, strlen('identity.'))]));
        $data = $result->data['result'] ?? null;
        if (! $result->ok() || $result->pending() || ! is_array($data)) {
            throw new CapabilityUnavailable('moderation.identity.'.$purpose, 'identity', 'wire:'.$operation.'_unavailable');
        }

        return $fresh ? $data : $this->answers[$key] = $data;
    }
}
