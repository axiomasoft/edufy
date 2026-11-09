<?php

declare(strict_types=1);

namespace AiCore\Application\Run;

use AiCore\Domain\Models\AiRunIntent;
use Illuminate\Support\Facades\DB;

/**
 * Re-drives intents whose reserve outcome is unknown (pending_reserve after a crash, reserve_unknown after a
 * timeout/lost reply). Commerce is idempotent per operation id, so the retry returns the reservation it may already
 * hold. After MAX_ATTEMPTS the intent stays unknown with reason operator_needed and is no longer retried automatically.
 */
final readonly class ReconcileRunIntents
{
    public const MAX_ATTEMPTS = ReserveRunIntent::MAX_ATTEMPTS;

    public const STALE_SECONDS = 60;

    public function __construct(private ReserveRunIntent $reserve) {}

    /** @return array{retried: int, operator_needed: int} */
    public function execute(string $schoolId): array
    {
        $retried = 0;
        $operator = 0;
        $ids = AiRunIntent::query()
            ->where('ai_run_intents.school_id', $schoolId)
            ->whereIn('state', [AiRunIntent::PENDING, AiRunIntent::UNKNOWN])
            // Parked obligations retain custody but must not occupy the bounded automatic queue.
            // NOT(non-null AND parked) includes NULL reasons without an OR rejected by TenantSqlGuard.
            ->whereNot(static fn ($query) => $query->whereNotNull('ai_run_intents.reason')
                ->where(column: 'ai_run_intents.reason', operator: '=', value: 'operator_needed'))
            ->where('updated_at', '<=', now()->subSeconds(self::STALE_SECONDS))
            ->orderBy('updated_at')->limit(100)->pluck('id');
        foreach ($ids as $id) {
            $intent = AiRunIntent::query()->where('ai_run_intents.school_id', $schoolId)->whereKey($id)->firstOrFail();
            if ($intent->attempts >= self::MAX_ATTEMPTS) {
                DB::transaction(fn () => AiRunIntent::query()->where('ai_run_intents.school_id', $schoolId)->whereKey($id)
                    ->whereIn('state', [AiRunIntent::PENDING, AiRunIntent::UNKNOWN])->update(['reason' => 'operator_needed', 'updated_at' => now()]));
                $operator++;

                continue;
            }
            $result = $this->reserve->execute($schoolId, (string) $id);
            if ($result->attempts === $intent->attempts && $result->reason === 'operator_needed') {
                $operator++;
            } else {
                $retried++;
            }
        }

        return ['retried' => $retried, 'operator_needed' => $operator];
    }
}
