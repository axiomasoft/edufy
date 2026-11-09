<?php

declare(strict_types=1);

namespace Government\Contracts;

interface VettingExecutionAdmissionPort
{
    public function requireExecution(): void;
}
