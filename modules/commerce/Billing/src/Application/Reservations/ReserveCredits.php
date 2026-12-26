<?php

declare(strict_types=1);

namespace Billing\Application\Reservations;

use Billing\Application\Gate\CheckOverdueInvoices;
use Billing\Application\Ports\AdmissionMetrics;
use Billing\Domain\Models\CreditAccount;
use Billing\Domain\Models\Reservation;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * commerce.reservations.reserve. One reservation per (caller, operation_id): the same request hash returns the
 * stored reservation, a different hash is a conflict. Amounts are credits in minor units (1/10000, currency XCR). The
 * credit account row is locked, so concurrent reserves never exceed balance minus all unsettled reservations, including expired busy operations.
 */
final readonly class ReserveCredits
{
    public const string CURRENCY = 'XCR';

    public function __construct(private CheckOverdueInvoices $overdue, private AdmissionMetrics $metrics) {}

    /** @return array{reservation: Reservation, replayed: bool} */
    public function reserve(string $caller, string $operationId, string $requestHash, string $accountRef, int $amountMinor, string $purpose, int $leaseSeconds): array
    {
        $existing = $this->existing($caller, $operationId, $requestHash);
        if ($existing !== null) {
            return ['reservation' => $existing, 'replayed' => true];
        }
        try {
            return DB::transaction(function () use ($caller, $operationId, $requestHash, $accountRef, $amountMinor, $purpose, $leaseSeconds): array {
                $accounts = CreditAccount::query();
                if (str_starts_with($accountRef, 'school:') && Str::isUuid(substr($accountRef, 7))) {
                    $accounts->whereIn('holder_type', CreditAccount::SCHOOL_HOLDER_TYPES)->where('holder_id', substr($accountRef, 7));
                } elseif (Str::isUuid($accountRef)) {
                    $accounts->whereKey($accountRef);
                } else {
                    throw new ReservationRejected('commerce.account_not_found', notFound: true);
                }
                $matches = $accounts->orderBy('id')->lockForUpdate()->limit(2)->get();
                if ($matches->count() > 1) {
                    throw new ReservationRejected('commerce.account_ambiguous');
                }
                $account = $matches->first();
                if ($account === null) {
                    throw new ReservationRejected('commerce.account_not_found', notFound: true);
                }
                // A retry may have waited behind the original operation's account lock. Replay before checking
                // today's policy or capacity, including when the original hold used the entire balance.
                $existing = $this->existing($caller, $operationId, $requestHash);
                if ($existing !== null) {
                    return ['reservation' => $existing, 'replayed' => true];
                }
                if ($this->overdue->blocksNewAi(accountId: $account->id)) {
                    throw new ReservationRejected('commerce.overdue_invoice');
                }
                $accountRef = $account->id;
                $now = CarbonImmutable::now();
                $live = (string) Reservation::query()->where('account_ref', $accountRef)->whereIn('state', ['reserved', 'expired'])
                    ->sum('amount_minor');
                $balanceMinor = bcmul((string) $account->balance, '10000', 0);
                if (bccomp(bcsub($balanceMinor, $live, 0), (string) $amountMinor, 0) < 0) {
                    throw new ReservationRejected('commerce.insufficient_credits');
                }

                $writer = DB::table('trf_cutover_journal')->where(['space_id' => config('tariffler.space_id'), 'account_id' => $accountRef])->value('writer_owner');
                if ($writer === 'tariffler') {
                    throw new ReservationRejected('commerce.account_requires_tariffler');
                }
                $reservation = Reservation::query()->create([
                    'caller' => $caller, 'operation_id' => $operationId, 'request_hash' => $requestHash, 'account_ref' => $accountRef,
                    'amount_minor' => $amountMinor, 'currency' => self::CURRENCY, 'purpose' => $purpose, 'state' => 'reserved',
                    'lease_until' => $now->addSeconds($leaseSeconds),
                ])->fresh();
                DB::table('bil_reservation_routing')->insert([
                    'reservation_id' => $reservation->id, 'canonical_version' => 'v1', 'financial_owner' => 'legacy',
                    'caller_service' => $caller, 'account_id' => $accountRef, 'external_reserve_key' => $operationId,
                    'canonical_request_hash' => $requestHash, 'state' => 'reserved', 'lease_expires_at' => $reservation->lease_until,
                    'reserved_credits_minor' => (string) $amountMinor,
                ]);

                return ['reservation' => $reservation, 'replayed' => false];
            });
        } catch (UniqueConstraintViolationException) {
            // A concurrent retry of the same caller operation won the insert.
            $existing = $this->existing($caller, $operationId, $requestHash);
            if ($existing === null) {
                throw new ReservationRejected('commerce.reservation_race');
            }

            return ['reservation' => $existing, 'replayed' => true];
        } catch (ReservationRejected $error) {
            // Count actual admission refusals, not conflicts or successful operation/command replays. The adopted
            // daily cache counter is observational: it is neither a durable receipt nor rolled back with SQL.
            if (in_array($error->reason, ['commerce.account_not_found', 'commerce.overdue_invoice', 'commerce.insufficient_credits'], true)) {
                $this->metrics->recordDenial();
            }

            throw $error;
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
