<?php

declare(strict_types=1);

namespace Billing\Contracts;

interface AiTaskCreditScan
{
    /** @return list<string> */
    public function unconsumedCompletedTaskIds(): array;

    /** @return list<string> */
    public function terminalTaskIdsWithConsume(): array;
}
