<?php

declare(strict_types=1);

namespace Social\Infrastructure\Clients\Identity;

use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\WireClient;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Community side of identity.principal.resolve: one batched read of principal facts.
 * Never called inside a DB transaction (no HTTP under SQL locks); an unclear answer fails closed.
 */
final class IdentityPrincipals
{
    /** @var array<string, array<string, mixed>> Query answers already read in this request/job (bound scoped). */
    private array $answers = [];

    private const string PREFIX = 'community.identity.';

    /** @var array<string, array<string, mixed>> Facts read before the transaction, for this request/job only (bound scoped). */
    private array $known = [];

    public function __construct(private readonly WireClient $client) {}

    /**
     * Pre-fetch pattern (D-22): read the facts a transaction or state machine will need before it opens, in one batch;
     * inside the transaction only these facts are served and a miss fails closed (CapabilityUnavailable prefetch_missing) (no HTTP under SQL locks).
     *
     * @param  list<string>  $accountIds
     */
    public function prefetch(array $accountIds, string $purpose = 'prefetch'): void
    {
        try {
            $this->fetch($accountIds, $purpose);
        } catch (CapabilityUnavailable) {
            // Best effort: an unread fact fails closed where it is needed (one() inside the transaction).
        }
    }

    /** @param  list<string>  $accountIds */
    private function fetch(array $accountIds, string $purpose): void
    {
        $missing = array_values(array_diff(array_unique(array_filter($accountIds, static fn (mixed $id): bool => is_string($id) && Str::isUuid($id))), array_keys($this->known)));
        foreach (array_chunk($missing, 200) as $batch) {
            if (DB::transactionLevel() > 0) {
                throw new CapabilityUnavailable(self::PREFIX.$purpose, 'identity', 'prefetch_missing'); // never HTTP under an open transaction (D-22)
            }
            $result = $this->client->call('identity.principal.resolve', ['account_ids' => $batch],
                new CallContext(CallContext::uuid(), CallContext::uuid(), ['type' => 'platform', 'owner' => 'identity', 'id' => null, 'purpose' => 'principal.resolve']));
            $accounts = $result->data['result']['accounts'] ?? null;
            if (! $result->ok() || $result->pending() || ! is_array($accounts) || count($accounts) !== count($batch)) {
                throw new CapabilityUnavailable(self::PREFIX.$purpose, 'identity', 'wire:principal_unavailable');
            }
            foreach ($accounts as $row) {
                if (! is_array($row) || ! in_array($row['account_id'] ?? null, $batch, true)) {
                    throw new CapabilityUnavailable(self::PREFIX.$purpose, 'identity', 'wire:principal_unavailable');
                }
                $this->known[$row['account_id']] = $row;
            }
        }
    }

    /**
     * Any identity read; the envelope is school-scoped when a school is named (consent reads), else platform. An unclear answer fails closed.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function call(string $operation, array $payload, string $purpose, ?string $schoolId = null): array
    {
        $key = hash('sha256', $operation."\0".json_encode([$payload, func_get_args()[3] ?? null]));
        if (isset($this->answers[$key])) {
            return $this->answers[$key];
        }
        if (DB::transactionLevel() > 0) {
            // Not pre-fetched before the transaction: fail closed, never HTTP under SQL locks (D-22).
            throw new CapabilityUnavailable('community.identity.'.$purpose, 'identity', 'prefetch_missing');
        }
        $result = $this->client->call($operation, $payload,
            new CallContext(CallContext::uuid(), CallContext::uuid(), ['type' => $schoolId === null ? 'platform' : 'school', 'owner' => 'identity', 'id' => $schoolId, 'purpose' => substr($operation, strlen('identity.'))]));
        $data = $result->data['result'] ?? null;
        if (! $result->ok() || $result->pending() || ! is_array($data)) {
            throw new CapabilityUnavailable('community.identity.'.$purpose, 'identity', 'wire:'.$operation.'_unavailable');
        }

        return $this->answers[$key] = $data;
    }

    /**
     * @return array{account_id: string, exists: bool, canonical_id: ?string, history_ids: list<string>, status: string,
     *     writable: bool, platform_administrator: bool, notifiable: bool, age: array{years: ?int, band: ?string, minor: ?bool}}
     */
    public function one(string $accountId, string $purpose): array
    {
        if (isset($this->known[$accountId])) {
            return $this->known[$accountId];
        }
        if (DB::transactionLevel() > 0) {
            // Not pre-fetched before the transaction: fail closed, never HTTP under SQL locks (D-22).
            throw new CapabilityUnavailable(self::PREFIX.$purpose, 'identity', 'prefetch_missing');
        }
        $result = $this->client->call('identity.principal.resolve', ['account_ids' => [$accountId]],
            new CallContext(CallContext::uuid(), CallContext::uuid(), ['type' => 'platform', 'owner' => 'identity', 'id' => null, 'purpose' => 'principal.resolve']));
        $accounts = $result->data['result']['accounts'] ?? null;
        $row = is_array($accounts) && count($accounts) === 1 ? $accounts[0] : null;
        if (! $result->ok() || $result->pending() || ! is_array($row) || ($row['account_id'] ?? null) !== $accountId) {
            throw new CapabilityUnavailable('community.identity.'.$purpose, 'identity', 'wire:principal_unavailable');
        }

        return $this->known[$accountId] = $row;
    }
}
