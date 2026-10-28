<?php

declare(strict_types=1);

namespace AiCore\Application\Run;

use AiCore\Domain\Models\AiRunIntent;
use Illuminate\Validation\ValidationException;

/** Paid runs always use the durable Commerce protocol; missing configuration fails closed. */
final readonly class RunIntentGate
{
    /** Credits carry 4 decimals; commerce amounts are XCR minor units. */
    private const MINOR_PER_CREDIT = '10000';

    public function __construct(
        private RecordRunIntent $record,
        private ReserveRunIntent $reserve,
    ) {}

    /** Returns the reserved intent, or null for a free run; throws on refusal or an undecided reservation. */
    public function admit(string $schoolId, string $agentCode, string $estimate, ?string $operationId = null, ?string $requestHash = null, ?string $consentRef = null): ?AiRunIntent
    {
        // A retry must keep the admitted charge, even if the catalog now makes the run free.
        // RecordRunIntent still verifies the immutable request, account, agent and consent below.
        $existing = $operationId === null ? null : AiRunIntent::query()->where('ai_run_intents.school_id', $schoolId)
            ->where('operation_id', $operationId)->first();
        $amountMinor = $existing?->amount_minor;
        if ($amountMinor === null) {
            if (preg_match('/^[0-9]+(?:\.[0-9]{1,4})?$/D', $estimate) !== 1) {
                throw ValidationException::withMessages(['credits' => ['Run estimate must be an exact non-negative credit amount with at most four decimals.']]);
            }
            $minor = bcmul($estimate, self::MINOR_PER_CREDIT, 0);
            if (bccomp($minor, (string) PHP_INT_MAX, 0) > 0) {
                throw ValidationException::withMessages(['credits' => ['Run estimate exceeds the supported minor-unit amount.']]);
            }
            $amountMinor = (int) $minor;
        }
        if ($amountMinor <= 0) {
            return null;
        }

        $intent = $this->record->execute($schoolId, $agentCode, 'school:'.$schoolId, $amountMinor, consentRef: $consentRef, dataRef: $requestHash, operationId: $operationId);
        $intent = $this->reserve->execute($schoolId, $intent->id);

        return match ($intent->state) {
            AiRunIntent::RESERVED => $intent,
            AiRunIntent::REJECTED => throw ValidationException::withMessages(['credits' => ['Недостаточно кредитов для запуска прогона.']]),
            default => throw ValidationException::withMessages(['credits' => ['Резервирование кредитов не подтверждено; повторите запуск позже.']]),
        };
    }

    public function link(AiRunIntent $intent, string $taskId): void
    {
        $updated = AiRunIntent::query()->where('ai_run_intents.school_id', $intent->school_id)->whereKey($intent->id)
            ->where('state', AiRunIntent::RESERVED)->whereNull('settlement_action')->whereNull('task_id')
            ->update(['task_id' => $taskId, 'updated_at' => now()]);
        $updated === 1 || throw new \LogicException('Intent already linked or selected for compensation.');
    }
}
