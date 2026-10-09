<?php

declare(strict_types=1);

namespace Billing\Application\Gate;

use Billing\Infrastructure\Gate\SlotReservationRepository;

final readonly class ReleaseReservation
{
    public function __construct(private SlotReservationRepository|false|null $slots = null) {}

    public function execute(string $taskId): void
    {
        \Billing\Infrastructure\Composition\OwnerAdmission::resolve($this->slots, \Billing\Infrastructure\Gate\SlotReservationRepository::class)->deleteByTaskId(taskId: $taskId);
    }
}
