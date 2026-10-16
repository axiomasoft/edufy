<?php

declare(strict_types=1);

namespace Billing\Application\Reservations;

use Billing\Contracts\CreditLedger;
use Billing\Domain\Models\Reservation;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * C4.1: capture/release of a reservation. The reservation row is locked: exactly one terminal transition wins.
 * Repeating the winning transition is a replay (same answer); the opposite one is a conflict. Capture debits the
 * ledger (consume, reference bil_reservation:<id>) in the same transaction; expiry blocks new dispatch, while a known outcome can settle its retained hold.
 */
final readonly class SettleReservation
{
    public const string REFERENCE_TYPE = 'bil_reservation';

    public function __construct(private CreditLedger $ledger) {}

    public function capture(string $caller, string $reservationId, int $amountMinor): Reservation
    {
        return DB::transaction(function () use ($caller, $reservationId, $amountMinor): Reservation {
            $row = $this->locked($caller, $reservationId);
            if ($row->state === 'captured') {
                if ($row->captured_minor !== $amountMinor) {
                    throw new ReservationRejected('commerce.capture_replayed_with_different_amount', idempotency: true);
                }

                return $row;
            }
            if (! in_array($row->state, ['reserved', 'expired'], true)) {
                throw new ReservationRejected('commerce.reservation_already_'.$row->state);
            }
            if ($amountMinor > $row->amount_minor) {
                throw new ReservationRejected('commerce.capture_exceeds_reservation');
            }
            // Retire this hold before the ledger checks remaining holds, in this same transaction.
            $row->forceFill(['state' => 'captured', 'captured_minor' => $amountMinor, 'settled_at' => CarbonImmutable::now(), 'revision' => $row->revision + 1])->save();
            $this->ledger->consume($row->account_ref, bcdiv((string) $amountMinor, '10000', 4), self::REFERENCE_TYPE, $row->id);

            return $row;
        });
    }

    public function release(string $caller, string $reservationId): Reservation
    {
        return DB::transaction(function () use ($caller, $reservationId): Reservation {
            $row = $this->locked($caller, $reservationId);
            if ($row->state === 'released') {
                return $row;
            }
            if (! in_array($row->state, ['reserved', 'expired'], true)) {
                throw new ReservationRejected('commerce.reservation_already_'.$row->state);
            }
            $row->forceFill(['state' => 'released', 'settled_at' => CarbonImmutable::now(), 'revision' => $row->revision + 1])->save();

            return $row;
        });
    }

    /**
     * Renew: a live reservation's lease becomes now + leaseSeconds (never shortened; 0 keeps it). An expired or settled
     * reservation cannot be renewed: an expired busy operation goes to reconcile (status), never a silent revival.
     */
    public function renew(string $caller, string $reservationId, int $leaseSeconds): Reservation
    {
        return DB::transaction(function () use ($caller, $reservationId, $leaseSeconds): Reservation {
            $row = $this->locked($caller, $reservationId);
            if ($row->state !== 'reserved') {
                throw new ReservationRejected('commerce.reservation_already_'.$row->state);
            }
            $now = CarbonImmutable::now();
            if ($row->lease_until <= $now) {
                throw new ReservationRejected('commerce.lease_expired');
            }
            $until = $now->addSeconds($leaseSeconds);
            if ($until > $row->lease_until) {
                $row->forceFill(['lease_until' => $until, 'revision' => $row->revision + 1])->save();
            }

            return $row;
        });
    }

    /** Status: a reserved row whose lease has passed reads as "expired" (derived; no write, nothing released). */
    public function status(string $caller, string $reservationId): Reservation
    {
        $row = Reservation::query()->whereKey($reservationId)->where('caller', $caller)->first();
        if ($row === null) {
            throw new ReservationRejected('commerce.reservation_not_found', notFound: true);
        }
        if ($row->state === 'reserved' && $row->lease_until <= CarbonImmutable::now()) {
            $row->state = 'expired';
        }

        return $row;
    }

    private function locked(string $caller, string $reservationId): Reservation
    {
        $row = Reservation::query()->whereKey($reservationId)->where('caller', $caller)->lockForUpdate()->first();
        if ($row === null) {
            throw new ReservationRejected('commerce.reservation_not_found', notFound: true);
        }

        return $row;
    }
}
