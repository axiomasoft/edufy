<?php

declare(strict_types=1);

namespace AiCore\Application\Reconciliation;

use AiCore\Domain\Models\AiTask;
use Billing\Domain\Models\CreditEntry;
use DateTimeInterface;
use Illuminate\Support\Collection;
use Platform\Domain\Models\ModelSnapshot;

final readonly class CreditSpendReport
{
    /**
     * @return array{
     *     period_from:string,
     *     period_to:string,
     *     total_consume:numeric-string,
     *     rows:list<array{
     *         agent_code:string,
     *         student_id:?string,
     *         initiated_by:?string,
     *         credits:numeric-string,
     *         task_count:int
     *     }>
     * }
     */
    public function execute(
        string $accountId,
        DateTimeInterface $from,
        DateTimeInterface $to,
    ): array {
        $entries = CreditEntry::query()
            ->where('account_id', $accountId)
            ->where('entry_type', 'consume')
            ->where('created_at', '>=', $from)
            ->where('created_at', '<=', $to)
            ->orderBy('created_at')
            ->get();

        $taskMorph = (new AiTask)->getMorphClass();
        $taskIds = $entries
            ->filter(fn (CreditEntry $entry): bool => $entry->reference_type === $taskMorph && $entry->reference_id !== null)
            ->pluck('reference_id')
            ->unique()
            ->values();

        $tasks = AiTask::query()
            ->whereIn('id', $taskIds)
            ->get()
            ->keyBy('id');

        /** @var Collection<string, array{agent_code:string, student_id:?string, initiated_by:?string, credits:numeric-string, task_count:int}> $rows */
        $rows = collect();

        foreach ($entries as $entry) {
            $task = is_string($entry->reference_id ?? null) ? $tasks->get($entry->reference_id) : null;
            $agentCode = $task->agent_code ?? 'unknown';
            $studentId = $task?->student_id;
            $initiatedBy = $task?->initiated_by;
            $key = implode(':', [$agentCode, $studentId ?? '-', $initiatedBy ?? '-']);

            $existing = $rows->get($key, [
                'agent_code' => $agentCode,
                'student_id' => $studentId,
                'initiated_by' => $initiatedBy,
                'credits' => '0.0000',
                'task_count' => 0,
            ]);

            $existing['credits'] = bcadd(
                $existing['credits'],
                bcmul(ModelSnapshot::numericFromScalar($entry->delta), '-1', 4),
                4,
            );
            $existing['task_count']++;
            $rows->put($key, $existing);
        }

        $totalConsume = $entries
            ->reduce(
                /**
                 * @param  numeric-string  $carry
                 * @return numeric-string
                 */
                fn (string $carry, CreditEntry $entry): string => bcadd(
                    $carry,
                    bcmul(ModelSnapshot::numericFromScalar($entry->delta), '-1', 4),
                    4,
                ),
                '0.0000',
            );

        return [
            'period_from' => $from->format(DateTimeInterface::ATOM),
            'period_to' => $to->format(DateTimeInterface::ATOM),
            'total_consume' => $totalConsume,
            'rows' => array_values($rows->sortByDesc('credits')->all()),
        ];
    }
}
