<?php

declare(strict_types=1);

namespace AiCore\Application\Run;

use AiCore\Application\Ports\Commerce\CommerceReservations;
use AiCore\Application\Ports\Commerce\ReservationAnswer;
use AiCore\Domain\Models\AiRunIntent;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Support\Facades\DB;
use LogicException;
use Throwable;

/**
 * Step 2 — ask commerce to reserve with the intent's operation id, outside any local transaction, then
 * persist the answer. An unknown answer (timeout, lost reply) is persisted as reserve_unknown and retried with the SAME
 * operation id, so commerce returns the reservation it may already hold instead of reserving twice.
 */
final readonly class ReserveRunIntent
{
    public const LEASE_SECONDS = 900;

    public const MAX_ATTEMPTS = 5;

    // Stop before Commerce's 30-day command-receipt retention boundary, as Content does.
    public const REPLAY_DAYS = 29;

    public function __construct(private CommerceReservations $reservations) {}

    public function execute(string $schoolId, string $intentId): AiRunIntent
    {
        DB::transactionLevel() === 0 || throw new LogicException('Reserve must not run inside a local transaction.');
        TenantKey::assertColumn(app(TenantContext::class), $schoolId);
        [$intent, $send] = DB::transaction(function () use ($schoolId, $intentId): array {
            $scoped = static fn () => AiRunIntent::query()->where('ai_run_intents.school_id', $schoolId)->whereKey($intentId);
            $row = $scoped()->lockForUpdate()->firstOrFail();
            if (! in_array($row->state, [AiRunIntent::PENDING, AiRunIntent::UNKNOWN], true)) {
                return [$row, false];
            }
            if ($row->attempts >= self::MAX_ATTEMPTS || $row->reason === 'operator_needed'
                || $row->created_at->lte(now()->subDays(self::REPLAY_DAYS))) {
                $scoped()->update(['reason' => 'operator_needed', 'updated_at' => now()]);

                return [$scoped()->firstOrFail(), false];
            }
            $scoped()->update(['attempts' => $row->attempts + 1, 'updated_at' => now()]);

            return [$scoped()->firstOrFail(), true];
        });
        if (! $send) {
            return $intent;
        }
        try {
            $answer = $this->reservations->reserve(
                operationId: $intent->operation_id, accountRef: $intent->account_ref,
                amountMinor: $intent->amount_minor, purpose: 'ai.run:'.$intent->agent_code, leaseSeconds: self::LEASE_SECONDS,
            );
        } catch (Throwable) {
            $answer = ReservationAnswer::unknown('transport_outcome_unknown');
        }

        return DB::transaction(function () use ($intent, $answer): AiRunIntent {
            $scoped = static fn () => AiRunIntent::query()->where('ai_run_intents.school_id', $intent->school_id)->whereKey($intent->id);
            $row = $scoped()->lockForUpdate()->firstOrFail();
            if (! in_array($row->state, [AiRunIntent::PENDING, AiRunIntent::UNKNOWN], true) || $row->attempts !== $intent->attempts) {
                return $row;
            }
            $scoped()->update(['updated_at' => now()] + match ($answer->outcome) {
                'reserved' => ['state' => AiRunIntent::RESERVED, 'reservation_id' => $answer->reservationId, 'lease_expires_at' => $answer->leaseExpiresAt, 'reason' => null],
                'rejected' => ['state' => AiRunIntent::REJECTED, 'reason' => $answer->reason],
                default => ['state' => AiRunIntent::UNKNOWN, 'reason' => $row->attempts >= self::MAX_ATTEMPTS ? 'operator_needed' : $answer->reason],
            });

            return $scoped()->firstOrFail();
        });
    }
}
