<?php

declare(strict_types=1);

namespace Billing\Application\Reservations;

use Billing\Domain\Models\CreditAccount;
use Billing\Domain\Models\Reservation;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * C4.1: commerce.reservations.reserve. One reservation per (caller, operation_id): the same request hash returns the
 * stored reservation, a different hash is a conflict. Amounts are credits in minor units (1/10000, currency XCR). The
 * credit account row is locked, so concurrent reserves never exceed balance minus live reservations.
 */
final readonly class ReserveCredits
{
    public const string CURRENCY = 'XCR';

    /** @return array{reservation: Reservation, replayed: bool} */
    public function reserve(string $caller, string $operationId, string $requestHash, string $accountRef, int $amountMinor, string $purpose, int $leaseSeconds): array
    {
        $existing = $this->existing($caller, $operationId, $requestHash);
        if ($existing !== null) {
            return ['reservation' => $existing, 'replayed' => true];
        }
        try {
            return DB::transaction(function () use ($caller, $operationId, $requestHash, $accountRef, $amountMinor, $purpose, $leaseSeconds): array {
                $account = CreditAccount::query()->whereKey($accountRef)->lockForUpdate()->first();
                if ($account === null) {
                    throw new ReservationRejected('commerce.account_not_found', notFound: true);
                }
                $now = CarbonImmutable::now();
                $live = (int) Reservation::query()->where('account_ref', $accountRef)->where('state', 'reserved')
                    ->where('lease_until', '>', $now)->sum('amount_minor');
                $balanceMinor = (int) bcmul((string) $account->balance, '10000', 0);
                if ($balanceMinor - $live < $amountMinor) {
                    throw new ReservationRejected('commerce.insufficient_credits');
                }

                return ['reservation' => Reservation::query()->create([
                    'caller' => $caller, 'operation_id' => $operationId, 'request_hash' => $requestHash, 'account_ref' => $accountRef,
                    'amount_minor' => $amountMinor, 'currency' => self::CURRENCY, 'purpose' => $purpose, 'state' => 'reserved',
                    'lease_until' => $now->addSeconds($leaseSeconds),
                ])->fresh(), 'replayed' => false];
            });
        } catch (UniqueConstraintViolationException) {
            // A concurrent retry of the same caller operation won the insert.
            $existing = $this->existing($caller, $operationId, $requestHash);
            if ($existing === null) {
                throw new ReservationRejected('commerce.reservation_race');
            }

            return ['reservation' => $existing, 'replayed' => true];
        }
    }

    private function existing(string $caller, string $operationId, string $requestHash): ?Reservation
    {
        $row = Reservation::query()->where('caller', $caller)->where('operation_id', $operationId)->first();
        if ($row !== null && ! hash_equals($row->request_hash, $requestHash)) {
            throw new ReservationRejected('commerce.operation_id_reused_with_different_body', idempotency: true);
        }

        return $row;
    }
}
