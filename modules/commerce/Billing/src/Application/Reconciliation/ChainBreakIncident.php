<?php

declare(strict_types=1);

namespace Billing\Application\Reconciliation;

use Billing\Domain\Events\ChainBreakDetected;
use Billing\Infrastructure\Metrics\BillingMetrics;
use Edufy\Kernel\Audit\AuditPort;
use Edufy\Kernel\Audit\AuditRecord;
use Edufy\Kernel\Events\EventBus;
use Edufy\Kernel\Events\EventRegistry;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Runtime\Composition\RuntimeOwnerAdmission;

final readonly class ChainBreakIncident
{
    public function __construct(
        private AuditPort|false|null $audit = null,
        private EventBus|false|null $events = null,
        private EventRegistry|false|null $registry = null,
        private TenantContext|false|null $tenant = null,
        private BillingMetrics|false|null $metrics = null,
    ) {}

    /**
     * @param  array<string, mixed>  $details
     */
    public function record(string $accountId, string $entryId, string $reason, array $details = []): void
    {
        RuntimeOwnerAdmission::requireFor('commerce.application.reconciliation.chainbreakincident.record', 'commerce');
        RuntimeOwnerAdmission::resolveCollaborator($this->audit, AuditPort::class)->write(new AuditRecord(
            action: 'billing.reconcile.chain_break',
            actorId: null,
            schoolId: RuntimeOwnerAdmission::resolveCollaborator($this->tenant, TenantContext::class)->key()->storedId(),
            objectType: 'credit_account',
            objectId: $accountId,
            payload: [
                'entry_id' => $entryId,
                'reason' => $reason,
                'details' => $details,
            ],
        ));

        RuntimeOwnerAdmission::resolveCollaborator($this->events, EventBus::class)->publish(new ChainBreakDetected(
            tenant: RuntimeOwnerAdmission::resolveCollaborator($this->tenant, TenantContext::class),
            registry: RuntimeOwnerAdmission::resolveCollaborator($this->registry, EventRegistry::class),
            payload: [
                'account_id' => $accountId,
                'entry_id' => $entryId,
                'reason' => $reason,
            ],
        ));

        RuntimeOwnerAdmission::resolveCollaborator($this->metrics, BillingMetrics::class)->recordChainBreak();
    }
}
