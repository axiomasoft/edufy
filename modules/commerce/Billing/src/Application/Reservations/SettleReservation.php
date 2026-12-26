<?php

declare(strict_types=1);

namespace Billing\Application\Reservations;

use Billing\Contracts\CreditLedger;
use Billing\Domain\Models\Reservation;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * capture/release of a reservation. The reservation row is locked: exactly one terminal transition wins.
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

            DB::table('bil_reservation_routing')->where('reservation_id', $row->id)->update([
                'state' => $row->state, 'state_version' => $row->revision, 'lease_expires_at' => $row->lease_until,
            ]);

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

            DB::table('bil_reservation_routing')->where('reservation_id', $row->id)->update([
                'state' => $row->state, 'state_version' => $row->revision, 'lease_expires_at' => $row->lease_until,
            ]);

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

            DB::table('bil_reservation_routing')->where('reservation_id', $row->id)->update([
                'state' => $row->state, 'state_version' => $row->revision, 'lease_expires_at' => $row->lease_until,
            ]);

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
        $this->assertLegacyRoute($row);
        if ($row->state === 'reserved' && $row->lease_until <= CarbonImmutable::now()) {
            $row->state = 'expired';
        }

        return $row;
    }

    private function assertLegacyRoute(Reservation $row): void
    {
        $routes = DB::table('bil_reservation_routing');
        $route = (clone $routes)->where('reservation_id', $row->id)->first();
        // A concurrently deployed v1 binary can create a new hold after the migration's backfill.
        if ($route === null) {
            $routes->insertOrIgnore(['reservation_id' => $row->id, 'canonical_version' => 'v1', 'financial_owner' => 'legacy',
                'caller_service' => $row->caller, 'account_id' => $row->account_ref, 'external_reserve_key' => $row->operation_id,
                'canonical_request_hash' => $row->request_hash, 'state_version' => $row->revision, 'state' => $row->state,
                'lease_expires_at' => $row->lease_until, 'reserved_credits_minor' => $row->amount_minor]);
            $route = $routes->where('reservation_id', $row->id)->first();
        }
        if ($route === null || $route->canonical_version !== 'v1' || $route->financial_owner !== 'legacy'
            || $route->caller_service !== $row->caller || $route->account_id !== $row->account_ref) {
            throw new ReservationRejected('commerce.reservation_route_mismatch');
        }
    }

    private function locked(string $caller, string $reservationId): Reservation
    {
        $row = Reservation::query()->whereKey($reservationId)->where('caller', $caller)->lockForUpdate()->first();
        if ($row === null) {
            throw new ReservationRejected('commerce.reservation_not_found', notFound: true);
        }

        $this->assertLegacyRoute($row);

        return $row;
    }
}
