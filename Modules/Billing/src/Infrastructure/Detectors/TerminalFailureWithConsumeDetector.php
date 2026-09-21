<?php

declare(strict_types=1);

namespace Billing\Infrastructure\Detectors;

use Billing\Contracts\AiTaskCreditScan;

final readonly class TerminalFailureWithConsumeDetector
{
    public function __construct(private AiTaskCreditScan $scan) {}

    /** @return list<string> */
    public function taskIds(): array
    {
        return $this->scan->terminalTaskIdsWithConsume();
    }
}
