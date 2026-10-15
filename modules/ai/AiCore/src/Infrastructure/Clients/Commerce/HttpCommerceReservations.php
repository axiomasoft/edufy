<?php

declare(strict_types=1);

namespace AiCore\Infrastructure\Clients\Commerce;

use AiCore\Application\Ports\Commerce\CommerceReservations;
use AiCore\Application\Ports\Commerce\ReservationAnswer;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\WireClient;
use Edufy\Wire\Outcome;
use Illuminate\Support\Str;

/**
 * C4.2 U2: commerce.reservations.reserve over the wire. The intent's operation id is the wire operation id (the owner's
 * idempotency key). A decided refusal (not applied, not retryable) is a rejection; anything the owner may or may not
 * have applied (timeout, lost reply, retryable unavailability) is unknown and is retried with the same id. A malformed
 * success is a contract violation and fails closed.
 */
final readonly class HttpCommerceReservations implements CommerceReservations
{
    public const OPERATION = 'commerce.reservations.reserve';

    public function __construct(private WireClient $client) {}

    public function reserve(string $operationId, string $accountRef, int $amountMinor, string $purpose, int $leaseSeconds): ReservationAnswer
    {
        $result = $this->client->call(self::OPERATION, [
            'account_ref' => $accountRef,
            'amount' => ['minor_units' => $amountMinor, 'unit' => 'XCR'],
            'purpose' => $purpose,
            'lease_seconds' => $leaseSeconds,
        ], new CallContext($operationId, (string) Str::uuid7(), ['type' => 'platform', 'owner' => 'commerce', 'id' => null, 'purpose' => 'reservations.reserve']));

        if ($result->ok()) {
            $reservation = is_array($result->data) ? ($result->data['result'] ?? null) : null;
            if (! is_array($reservation) || ! is_string($reservation['reservation_id'] ?? null) || ! is_string($reservation['lease_expires_at'] ?? null)) {
                throw new CapabilityUnavailable(self::OPERATION, 'commerce', 'contract_violation');
            }

            return ReservationAnswer::reserved($reservation['reservation_id'], $reservation['lease_expires_at']);
        }
        if ($result->outcome === Outcome::NotApplied && ! $result->retryable) {
            return ReservationAnswer::rejected(is_string($result->details['code'] ?? null) ? $result->details['code'] : 'commerce.'.($result->error?->value ?? 'rejected'));
        }

        return ReservationAnswer::unknown('wire:'.($result->error?->value ?? 'unknown').':'.$result->outcome->value);
    }
}
