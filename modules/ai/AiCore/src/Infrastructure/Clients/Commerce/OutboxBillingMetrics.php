<?php

declare(strict_types=1);

namespace AiCore\Infrastructure\Clients\Commerce;

use AiCore\Application\Ports\Commerce\BillingMetrics;
use AiCore\Domain\Events\CreditBijectionRepair;
use Edufy\Kernel\Events\EventBus;
use Edufy\Kernel\Events\EventRegistry;
use Edufy\Kernel\Tenancy\TenantContext;
use Illuminate\Support\Str;
use InvalidArgumentException;

/** Prepared for U6: the Commerce inbox consumes this existing event and deduplicates its telemetry. */
final readonly class OutboxBillingMetrics implements BillingMetrics
{
    public function __construct(private EventBus $events, private EventRegistry $registry, private TenantContext $tenant) {}

    public function recordBijectionRepair(string $operationId, string $kind, string $accountId, string $taskId, string $entryId): void
    {
        if (! in_array($this->tenant->key()->type, ['school', 'platform'], true)
            || ! in_array($kind, ['task_backfill', 'orphan_adjustment'], true)
            || ! Str::isUuid($operationId) || ! Str::isUuid($accountId) || ! Str::isUuid($taskId) || ! Str::isUuid($entryId)) {
            throw new InvalidArgumentException('Billing telemetry requires a scoped repair fact and UUID references.');
        }

        // EventBus's outbox requires the caller's local transaction; no HTTP or monetary repair is performed here.
        $this->events->publish(new CreditBijectionRepair($this->tenant, $this->registry, [
            'kind' => $kind, 'account_id' => $accountId, 'task_id' => $taskId, 'entry_id' => $entryId,
        ], eventId: $operationId));
    }
}
