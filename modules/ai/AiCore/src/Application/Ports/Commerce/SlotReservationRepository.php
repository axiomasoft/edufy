<?php

declare(strict_types=1);

namespace AiCore\Application\Ports\Commerce;

use AiCore\Application\Ports\Commerce\SlotReservation;

/** Local consumer copy of Billing/Infrastructure/Gate/SlotReservationRepository (owner: commerce); disposition pending:C4.1 (A2.4). */
interface SlotReservationRepository
{
    /** @return numeric-string */
    public function sumActiveEstimates(string $accountId, int $ttlMinutes): string;

    /**
     * @param  array{
     *     task_id: string,
     *     agent_code: string,
     *     subject_type: ?string,
     *     subject_id: ?string,
     *     credit_account_id: ?string,
     *     estimate: string,
     *     started_at: \DateTimeInterface,
     *     contour: ?string,
     * }  $slot
     */
    public function insert(array $slot): void;

    public function deleteByTaskId(string $taskId): void;

    /** @return list<SlotReservation> */
    public function expiredWithoutEscalation(int $ttlMinutes): array;

    public function markEscalated(string $taskId): void;

    public function explainAggregatePlan(string $accountId, int $ttlMinutes): string;
}
