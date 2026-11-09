<?php

declare(strict_types=1);

namespace Government\Infrastructure\Composition;

use Government\Contracts\VettingExecutionAdmissionPort;

final class VettingExecutionAdmission implements VettingExecutionAdmissionPort
{
    public function requireExecution(): void
    {
        GovernmentAdmission::require('government.vetting.execute');
    }
}
