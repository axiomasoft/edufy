<?php

declare(strict_types=1);

namespace Billing\Application\Gate;

use Billing\Infrastructure\Gate\SlotReservationRepository;

final readonly class ReleaseReservation
{
    public function __construct(private SlotReservationRepository $slots) {}

    public function execute(string $taskId): void
    {
        $this->slots->deleteByTaskId(taskId: $taskId);
    }
}
