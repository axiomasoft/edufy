<?php

declare(strict_types=1);

namespace AiCore\Contracts\Run;

use AiCore\Domain\Models\AiRunIntent;
use AiCore\Domain\Models\AiTask;

interface PaymentGuardPort
{
    public function assertAdmittedForPublication(AiTask $task, ?AiRunIntent $intent): void;
}
