<?php

declare(strict_types=1);

namespace AiCore\Application\Reconciliation;

use AiCore\Application\Ports\Commerce\CreditEntryData;
use AiCore\Application\Ports\Commerce\CreditEntryType;
use AiCore\Application\Ports\Commerce\CreditLedgerQuery;
use AiCore\Domain\Models\AiTask;
use DateTimeInterface;
use Edufy\Kernel\Support\ModelSnapshot;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Runtime\Composition\RuntimeOwnerAdmission;
use Illuminate\Support\Collection;
use Illuminate\Support\LazyCollection;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;

final readonly class CreditSpendReport
{
    public function __construct(private CreditLedgerQuery|false|null $ledger = null, private TenantContext|false|null $tenant = null) {}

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
        RuntimeOwnerAdmission::requireFor('ai.application.reconciliation.creditspendreport.execute', 'ai');
        if (RuntimeOwnerAdmission::resolveCollaborator($this->tenant, TenantContext::class)->key()->type !== 'school') {
            throw new InvalidArgumentException('Credit spend report requires an explicit school context.');
        }
        $activity = RuntimeOwnerAdmission::resolveCollaborator($this->ledger, CreditLedgerQuery::class)->entriesFor(accountId: $accountId, from: $from, to: $to);
        /** @var Collection<string, array{agent_code:string, student_id:?string, initiated_by:?string, credits:numeric-string, task_count:int}> $rows */
        $rows = collect();
        $totalConsume = '0.0000';
        foreach (LazyCollection::make(static fn (): iterable => $activity)->values()->chunk(500) as $batch) {
            $entries = $batch->filter(static fn (CreditEntryData $entry): bool => $entry->entryType === CreditEntryType::Consume)->collect();
            $taskMorph = (new AiTask)->getMorphClass();
            $taskIds = $entries
                ->filter(static fn (CreditEntryData $entry): bool => $entry->referenceType === $taskMorph && Str::isUuid($entry->referenceId ?? ''))
                ->map(static fn (CreditEntryData $entry): string => (string) $entry->referenceId)
                ->unique()
                ->values();

            $tasks = AiTask::query()
                ->whereIn('id', $taskIds)
                ->get()
                ->keyBy('id');

            $reservationIds = $entries->filter(static fn (CreditEntryData $entry): bool => $entry->referenceType === 'bil_reservation' && Str::isUuid($entry->referenceId ?? ''))
                ->map(static fn (CreditEntryData $entry): string => $entry->referenceId)->unique()->values();
            $reservationTasks = $reservationIds->isEmpty() ? collect() : AiTask::query()->whereIn('reservation_id', $reservationIds)->get()->groupBy('reservation_id');

            foreach ($entries as $entry) {
                $task = $entry->referenceType === $taskMorph ? $tasks->get($entry->referenceId) : null;
                if ($entry->referenceType === 'bil_reservation') {
                    $matches = $reservationTasks->get($entry->referenceId, collect());
                    if ($matches->count() > 1) {
                        throw new LogicException('Ambiguous native reservation attribution.');
                    }
                    $task = $matches->first();
                }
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
                    $totalConsume,
                );
        }

        return [
            'period_from' => $from->format(DateTimeInterface::ATOM),
            'period_to' => $to->format(DateTimeInterface::ATOM),
            'total_consume' => $totalConsume,
            'rows' => array_values($rows->sortByDesc('credits')->all()),
        ];
    }
}
