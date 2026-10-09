<?php

declare(strict_types=1);

namespace Billing\Infrastructure\Detectors;

use Billing\Contracts\AiTaskCreditScan;

final readonly class TerminalFailureWithConsumeDetector
{
    public function __construct(private AiTaskCreditScan|false|null $scan = null) {}

    /** @return list<string> */
    public function taskIds(): array
    {
        return \Billing\Infrastructure\Composition\OwnerAdmission::resolve($this->scan, \Billing\Contracts\AiTaskCreditScan::class)->terminalTaskIdsWithConsume();
    }
}
