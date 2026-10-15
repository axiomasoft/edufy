<?php

declare(strict_types=1);

namespace AiCore\Application\Run;

use AiCore\Application\Ports\Commerce\CommerceReservations;
use AiCore\Domain\Models\AiRunIntent;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * C4.2 U1/U2: step 2 — ask commerce to reserve with the intent's operation id, outside any local transaction, then
 * persist the answer. An unknown answer (timeout, lost reply) is persisted as reserve_unknown and retried with the SAME
 * operation id, so commerce returns the reservation it may already hold instead of reserving twice.
 */
final readonly class ReserveRunIntent
{
    public const LEASE_SECONDS = 900;

    public function __construct(private CommerceReservations $reservations) {}

    public function execute(string $schoolId, string $intentId): AiRunIntent
    {
        DB::transactionLevel() === 0 || throw new LogicException('Reserve must not run inside a local transaction.');
        $intent = AiRunIntent::query()->where('ai_run_intents.school_id', $schoolId)->findOrFail($intentId);
        if (! in_array($intent->state, [AiRunIntent::PENDING, AiRunIntent::UNKNOWN], true)) {
            return $intent;
        }

        $answer = $this->reservations->reserve(
            operationId: $intent->operation_id,
            accountRef: $intent->account_ref,
            amountMinor: $intent->amount_minor,
            purpose: 'ai.run:'.$intent->agent_code,
            leaseSeconds: self::LEASE_SECONDS,
        );

        return DB::transaction(function () use ($intent, $answer): AiRunIntent {
            $scoped = static fn () => AiRunIntent::query()->where('ai_run_intents.school_id', $intent->school_id)->whereKey($intent->id);
            $row = $scoped()->lockForUpdate()->firstOrFail();
            if (! in_array($row->state, [AiRunIntent::PENDING, AiRunIntent::UNKNOWN], true)) {
                return $row;
            }
            $scoped()->update(['attempts' => $row->attempts + 1, 'updated_at' => now()] + match ($answer->outcome) {
                'reserved' => ['state' => AiRunIntent::RESERVED, 'reservation_id' => $answer->reservationId, 'lease_expires_at' => $answer->leaseExpiresAt, 'reason' => null],
                'rejected' => ['state' => AiRunIntent::REJECTED, 'reason' => $answer->reason],
                default => ['state' => AiRunIntent::UNKNOWN, 'reason' => $answer->reason],
            });

            return $scoped()->firstOrFail();
        });
    }
}
