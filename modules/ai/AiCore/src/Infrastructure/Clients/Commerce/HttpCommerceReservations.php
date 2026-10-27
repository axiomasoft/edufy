<?php

declare(strict_types=1);

namespace AiCore\Infrastructure\Clients\Commerce;

use AiCore\Application\Ports\Commerce\CommerceReservations;
use AiCore\Application\Ports\Commerce\ReservationAnswer;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\WireClient;
use Edufy\Wire\Client\WireResult;
use Edufy\Wire\Outcome;
use Illuminate\Support\Str;

/**
 * commerce.reservations.reserve over the wire. The intent's operation id is the wire operation id (the owner's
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

        if ($result->ok() && ! $result->pending()) {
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

    public function capture(string $operationId, string $reservationId, int $amountMinor): ReservationAnswer
    {
        $result = $this->client->call('commerce.reservations.capture', [
            'reservation_id' => $reservationId, 'amount' => ['minor_units' => $amountMinor, 'unit' => 'XCR'],
        ], $this->context($operationId, 'reservations.capture'));

        return $this->settlementAnswer($result, $reservationId, 'captured');
    }

    public function release(string $operationId, string $reservationId): ReservationAnswer
    {
        $result = $this->client->call('commerce.reservations.release', ['reservation_id' => $reservationId], $this->context($operationId, 'reservations.release'));

        return $this->settlementAnswer($result, $reservationId, 'released');
    }

    public function renew(string $operationId, string $reservationId, int $leaseSeconds): ReservationAnswer
    {
        $result = $this->client->call('commerce.reservations.renew', [
            'reservation_id' => $reservationId, 'lease_seconds' => $leaseSeconds,
        ], $this->context($operationId, 'reservations.renew'));
        if ($result->ok() && ! $result->pending()) {
            $row = is_array($result->data) ? ($result->data['result'] ?? null) : null;
            if (is_array($row) && ($row['reservation_id'] ?? null) === $reservationId && is_string($row['lease_expires_at'] ?? null)) {
                return ReservationAnswer::reserved($reservationId, $row['lease_expires_at']);
            }

            return ReservationAnswer::unknown('contract_violation');
        }
        if ($result->outcome === Outcome::NotApplied && ! $result->retryable) {
            return ReservationAnswer::rejected('commerce.'.($result->error?->value ?? 'rejected'));
        }

        return ReservationAnswer::unknown('renew_outcome_unknown');
    }

    private function context(string $operationId, string $purpose): CallContext
    {
        return new CallContext($operationId, (string) Str::uuid7(), ['type' => 'platform', 'owner' => 'commerce', 'id' => null, 'purpose' => $purpose]);
    }

    public function status(string $reservationId): ReservationAnswer
    {
        $result = $this->client->call('commerce.reservations.status', ['reservation_id' => $reservationId], $this->context((string) Str::uuid7(), 'reservations.status'));
        if (! $result->ok() || $result->pending()) {
            return ReservationAnswer::unknown('status_unavailable');
        }
        $row = is_array($result->data) ? ($result->data['result'] ?? null) : null;
        if (! is_array($row) || ($row['reservation_id'] ?? null) !== $reservationId) {
            return ReservationAnswer::unknown('contract_violation');
        }

        return match ($row['state'] ?? null) {
            'reserved' => is_string($row['lease_expires_at'] ?? null)
                ? ReservationAnswer::reserved($reservationId, $row['lease_expires_at'])
                : ReservationAnswer::unknown('contract_violation'),
            'captured', 'released' => ReservationAnswer::settled($row['state'], $reservationId),
            'expired' => ReservationAnswer::expired($reservationId),
            default => ReservationAnswer::unknown('contract_violation'),
        };
    }

    private function settlementAnswer(WireResult $result, string $reservationId, string $expected): ReservationAnswer
    {
        if ($result->ok() && ! $result->pending()) {
            $row = is_array($result->data) ? ($result->data['result'] ?? null) : null;
            if (! is_array($row) || ($row['reservation_id'] ?? null) !== $reservationId || ($row['state'] ?? null) !== $expected) {
                return ReservationAnswer::unknown('contract_violation');
            }

            return ReservationAnswer::settled($expected, $reservationId);
        }
        if ($result->outcome === Outcome::NotApplied && ! $result->retryable) {
            return ReservationAnswer::rejected('commerce.'.($result->error?->value ?? 'rejected'));
        }

        return ReservationAnswer::unknown('wire:'.($result->error?->value ?? 'unknown').':'.$result->outcome->value);
    }
}
