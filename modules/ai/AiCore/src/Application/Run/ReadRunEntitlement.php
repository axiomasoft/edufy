<?php

declare(strict_types=1);

namespace AiCore\Application\Run;

use AiCore\Application\Ports\Commerce\EntitlementPort;
use AiCore\Domain\Models\AiTask;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Support\Facades\DB;
use LogicException;

/** Current money authority for disclosure, after local capture proof; never a network call under SQL locks. */
final readonly class ReadRunEntitlement
{
    public function isGranted(AiTask $task): bool
    {
        if (bccomp($task->credits_cost, '0', 4) <= 0 && $task->reservation_id === null) {
            return true;
        }
        if ($task->school_id === null) {
            return false;
        }
        TenantKey::assertColumn(app(TenantContext::class), $task->school_id);
        if (DB::transactionLevel() !== 0) {
            throw new LogicException('Paid disclosure requires a current Commerce read outside a local transaction.');
        }

        return app(EntitlementPort::class)->isAgentEnabled(schoolId: $task->school_id, agentCode: $task->agent_code);
    }
}
