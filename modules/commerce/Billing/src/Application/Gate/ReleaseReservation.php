<?php

declare(strict_types=1);

namespace Billing\Application\Gate;

use Billing\Infrastructure\Gate\SlotReservationRepository;
use Edufy\Runtime\Composition\RuntimeOwnerAdmission;

final readonly class ReleaseReservation
{
    public function __construct(private SlotReservationRepository|false|null $slots = null) {}

    public function execute(string $taskId): void
    {
        RuntimeOwnerAdmission::resolveCollaborator($this->slots, SlotReservationRepository::class)->deleteByTaskId(taskId: $taskId);
    }
}
