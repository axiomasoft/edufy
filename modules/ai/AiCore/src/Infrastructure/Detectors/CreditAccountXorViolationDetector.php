<?php

declare(strict_types=1);

namespace AiCore\Infrastructure\Detectors;

use AiCore\Domain\Models\AiTask;
use AiCore\Infrastructure\Composition\OwnerAdmission;
use Edufy\Kernel\Support\ModelSnapshot;

final readonly class CreditAccountXorViolationDetector
{
    /** @return list<string> */
    public function taskIds(): array
    {
        OwnerAdmission::require('ai.infrastructure.detectors.creditaccountxorviolationdetector.taskIds');

        return ModelSnapshot::stringList(AiTask::query()
            ->where('credits_cost', '>', 0)
            ->whereNull('credit_account_id')
            ->whereNull('reservation_id')
            ->orderBy('id')->pluck('id')->all());
    }
}
