<?php

declare(strict_types=1);

namespace AiCore\Application\Reconciliation;

use AiCore\Domain\Models\AiTask;
use AiCore\Application\Ports\Commerce\CreditEntryData;
use AiCore\Application\Ports\Commerce\CreditEntryType;
use AiCore\Application\Ports\Commerce\CreditLedgerQuery;
use DateTimeInterface;
use Illuminate\Support\Collection;
use Edufy\Kernel\Support\ModelSnapshot;

final readonly class CreditSpendReport
{
    public function __construct(private CreditLedgerQuery|false|null $ledger = null) {}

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
        \AiCore\Infrastructure\Composition\OwnerAdmission::require('ai.application.reconciliation.creditspendreport.execute');
        $entries = \AiCore\Infrastructure\Composition\OwnerAdmission::resolve($this->ledger, \AiCore\Application\Ports\Commerce\CreditLedgerQuery::class)->entriesFor(accountId: $accountId, from: $from, to: $to)
            ->filter(static fn (CreditEntryData $entry): bool => $entry->entryType === CreditEntryType::Consume)
            ->values();

        $taskMorph = (new AiTask)->getMorphClass();
        $taskIds = $entries
            ->filter(static fn (CreditEntryData $entry): bool => $entry->referenceType === $taskMorph && $entry->referenceId !== null)
            ->map(static fn (CreditEntryData $entry): string => (string) $entry->referenceId)
            ->unique()
            ->values();

        $tasks = AiTask::query()
            ->whereIn('id', $taskIds)
            ->get()
            ->keyBy('id');

        /** @var Collection<string, array{agent_code:string, student_id:?string, initiated_by:?string, credits:numeric-string, task_count:int}> $rows */
        $rows = collect();

        foreach ($entries as $entry) {
            $task = is_string($entry->referenceId) ? $tasks->get($entry->referenceId) : null;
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
                fn (string $carry, CreditEntryData $entry): string => bcadd(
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
