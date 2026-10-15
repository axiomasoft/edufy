<?php

declare(strict_types=1);

namespace AiCore\Application\Ports\Commerce;

/** Local consumer copy of Billing/Contracts/AiTaskCreditScan (owner: commerce); disposition pending:C4.2 (A2.4; consumer wiring re-pointed from closed C4.1). */
interface AiTaskCreditScan
{
    /** @return list<string> */
    public function unconsumedCompletedTaskIds(): array;

    /** @return list<string> */
    public function terminalTaskIdsWithConsume(): array;
}
