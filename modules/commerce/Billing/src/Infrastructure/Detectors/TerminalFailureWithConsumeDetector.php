<?php

declare(strict_types=1);

namespace Billing\Infrastructure\Detectors;

use Billing\Contracts\AiTaskCreditScan;
use Billing\Infrastructure\Composition\OwnerAdmission;

final readonly class TerminalFailureWithConsumeDetector
{
    public function __construct(private AiTaskCreditScan|false|null $scan = null) {}

    /** @return list<string> */
    public function taskIds(): array
    {
        return OwnerAdmission::resolve($this->scan, AiTaskCreditScan::class)->terminalTaskIdsWithConsume();
    }
}
