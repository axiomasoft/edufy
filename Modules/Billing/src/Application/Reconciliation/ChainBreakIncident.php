<?php

declare(strict_types=1);

namespace Billing\Application\Reconciliation;

use Billing\Domain\Events\ChainBreakDetected;
use Billing\Infrastructure\Metrics\BillingMetrics;
use Platform\Contracts\AuditPort;
use Platform\Contracts\AuditRecord;
use Platform\Contracts\EventBus;
use Platform\Contracts\EventRegistry;
use Platform\Contracts\TenantContext;

final readonly class ChainBreakIncident
{
    public function __construct(
        private AuditPort $audit,
        private EventBus $events,
        private EventRegistry $registry,
        private TenantContext $tenant,
        private BillingMetrics $metrics,
    ) {}

    /**
     * @param  array<string, mixed>  $details
     */
    public function record(string $accountId, string $entryId, string $reason, array $details = []): void
    {
        $this->audit->write(new AuditRecord(
            action: 'billing.reconcile.chain_break',
            actorId: null,
            schoolId: $this->tenant->schoolId(),
            objectType: 'credit_account',
            objectId: $accountId,
            payload: [
                'entry_id' => $entryId,
                'reason' => $reason,
                'details' => $details,
            ],
        ));

        $this->events->publish(new ChainBreakDetected(
            tenant: $this->tenant,
            registry: $this->registry,
            payload: [
                'account_id' => $accountId,
                'entry_id' => $entryId,
                'reason' => $reason,
            ],
        ));

        $this->metrics->recordChainBreak();
    }
}
