<?php

declare(strict_types=1);

namespace AiCore\Infrastructure\Detectors;

use Illuminate\Support\Facades\DB;
use Platform\Domain\Models\ModelSnapshot;

final readonly class CreditAccountXorViolationDetector
{
    /** @return list<string> */
    public function taskIds(): array
    {
        \AiCore\Infrastructure\Composition\OwnerAdmission::require('ai.infrastructure.detectors.creditaccountxorviolationdetector.taskIds');
        return ModelSnapshot::stringList(DB::table('ai_tasks')
            ->where('credits_cost', '>', 0)
            ->whereNull('credit_account_id')
            ->orderBy('id')->pluck('id')->all());
    }
}
