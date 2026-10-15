<?php

declare(strict_types=1);

namespace AiCore\Application\Run;

use AiCore\Domain\Models\AiRunIntent;
use Illuminate\Validation\ValidationException;

/**
 * C4.2 U3: paid-run admission over commerce reservations. Enabled only when the commerce wire client is bound
 * (AI_COMMERCE_URL/_CREDENTIAL); otherwise StartAgentRun keeps the in-process credit gate (legacy until U4).
 * Order: intent committed → reserve outside any transaction → task created → intent linked to the task.
 */
final readonly class RunIntentGate
{
    /** Credits carry 4 decimals; commerce amounts are XCR minor units. */
    private const MINOR_PER_CREDIT = '10000';

    public function __construct(
        private RecordRunIntent $record,
        private ReserveRunIntent $reserve,
        private bool $enabled = false,
    ) {}

    public function enabled(): bool
    {
        return $this->enabled;
    }

    /** Returns the reserved intent, or null for a free run; throws on refusal or an undecided reservation. */
    public function admit(string $schoolId, string $agentCode, string $estimate): ?AiRunIntent
    {
        $amountMinor = (int) bcmul($estimate, self::MINOR_PER_CREDIT, 0);
        if ($amountMinor <= 0) {
            return null;
        }

        $intent = $this->record->execute($schoolId, $agentCode, 'school:'.$schoolId, $amountMinor);
        $intent = $this->reserve->execute($schoolId, $intent->id);

        return match ($intent->state) {
            AiRunIntent::RESERVED => $intent,
            AiRunIntent::REJECTED => throw ValidationException::withMessages(['credits' => ['Недостаточно кредитов для запуска прогона.']]),
            default => throw ValidationException::withMessages(['credits' => ['Резервирование кредитов не подтверждено; повторите запуск позже.']]),
        };
    }

    public function link(AiRunIntent $intent, string $taskId): void
    {
        AiRunIntent::query()->where('ai_run_intents.school_id', $intent->school_id)->whereKey($intent->id)
            ->update(['task_id' => $taskId, 'updated_at' => now()]);
    }
}
