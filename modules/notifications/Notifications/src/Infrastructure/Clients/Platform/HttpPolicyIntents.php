<?php

declare(strict_types=1);

namespace Notifications\Infrastructure\Clients\Platform;

use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\WireClient;
use Notifications\Application\Ports\Platform\PolicyIntents;

/** Preparation only: deliberately unbound; no credentials, grants or destructive integration are installed. */
final readonly class HttpPolicyIntents implements PolicyIntents
{
    private const POLICY = 'ntf.retention_days';

    private const UUID = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/D';

    private const DIGEST = '/^[0-9a-f]{64}$/D';

    /** A missing owner client/credential is unavailable, never an unscoped or local fallback. */
    public function __construct(private ?WireClient $client) {}

    public function acquire(string $schoolId, string $intentOperationId, string $batchHash): array
    {
        return $this->request('acquire', $schoolId, $intentOperationId, $batchHash);
    }

    public function read(string $schoolId, string $intentOperationId, string $batchHash): array
    {
        return $this->request('read', $schoolId, $intentOperationId, $batchHash);
    }

    private function request(string $method, string $schoolId, string $intentOperationId, string $batchHash): array
    {
        if (preg_match(self::UUID, $schoolId) !== 1 || preg_match(self::UUID, $intentOperationId) !== 1
            || preg_match(self::DIGEST, $batchHash) !== 1) {
            throw $this->unavailable($method, 'invalid_intent_identity');
        }
        if ($this->client === null) {
            throw $this->unavailable($method, 'missing_owner_credentials');
        }

        $payload = ['policy_key' => self::POLICY, 'batch_hash' => $batchHash];
        if ($method === 'read') {
            $payload['intent_operation_id'] = $intentOperationId;
        }
        $result = $this->client->call('platform.policy_intents.'.$method, $payload, new CallContext(
            operationId: $method === 'acquire' ? $intentOperationId : CallContext::uuid(),
            correlationId: CallContext::uuid(),
            scope: ['type' => 'school', 'owner' => 'platform', 'id' => $schoolId, 'purpose' => 'policy_intents.'.$method],
        ));
        if (! $result->ok() || $result->pending()) {
            // In particular, an unknown acquire outcome must be reconciled with the original identity.
            throw $this->unavailable($method, 'wire:'.($result->error->value ?? 'pending').':'.$result->outcome->value);
        }
        $record = is_array($result->data) ? ($result->data['result'] ?? null) : null;
        if (! is_array($record) || ($record['intent_operation_id'] ?? null) !== $intentOperationId
            || ($record['school_id'] ?? null) !== $schoolId || ($record['caller_service'] ?? null) !== 'notifications'
            || ($record['policy_key'] ?? null) !== self::POLICY || ($record['batch_hash'] ?? null) !== $batchHash
            || ! is_int($record['retention_days'] ?? null) || $record['retention_days'] < 1
            || ! in_array($record['status'] ?? null, ['in_flight', 'completed', 'not_executed'], true)
            || ! array_key_exists('completion_receipt_hash', $record)) {
            throw $this->unavailable($method, 'contract_violation');
        }
        $receipt = $record['completion_receipt_hash'];
        if (($record['status'] === 'in_flight' && $receipt !== null)
            || ($record['status'] !== 'in_flight' && (! is_string($receipt) || preg_match(self::DIGEST, $receipt) !== 1))) {
            throw $this->unavailable($method, 'contract_violation');
        }

        // Stored terminal fields are observations, not verified provider evidence or permission to release custody.
        return $record;
    }

    private function unavailable(string $method, string $reason): CapabilityUnavailable
    {
        return new CapabilityUnavailable('notifications.platform.policy_intents.'.$method, 'platform', $reason);
    }
}
