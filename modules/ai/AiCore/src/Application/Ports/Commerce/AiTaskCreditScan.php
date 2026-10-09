<?php

declare(strict_types=1);

namespace AiCore\Application\Ports\Commerce;

/** Local consumer copy of Billing/Contracts/AiTaskCreditScan (owner: commerce); disposition pending:C4.1 (A2.4). */
interface AiTaskCreditScan
{
    /** @return list<string> */
    public function unconsumedCompletedTaskIds(): array;

    /** @return list<string> */
    public function terminalTaskIdsWithConsume(): array;
}
