<?php

declare(strict_types=1);

namespace Billing\Application\Invoices;

use Billing\Domain\Models\Invoice;
use Edufy\Kernel\StateMachine\StateMachinePort;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\Composition\RuntimeOwnerAdmission;

final readonly class CancelInvoice
{
    public function __construct(
        private StateMachinePort|false|null $machines = null,
        private TenantContext|false|null $tenant = null,
        private ResolvePostpaidInvoicing|false|null $postpaid = null,
    ) {}

    public function execute(string $invoiceId, ?string $actorId = null): void
    {
        RuntimeOwnerAdmission::requireFor('commerce.application.invoices.cancelinvoice.execute', 'commerce');
        RuntimeOwnerAdmission::resolveCollaborator($this->tenant, TenantContext::class)->runFor(TenantKey::platform(), function () use ($invoiceId, $actorId): void {
            $snapshot = Invoice::query()->whereKey($invoiceId)->firstOrFail()->attributesToArray();

            RuntimeOwnerAdmission::resolveCollaborator($this->machines, StateMachinePort::class)->fire(
                edge: 'invoice.cancel',
                subjectType: 'invoice',
                subjectId: $invoiceId,
                actorId: $actorId,
                payload: RuntimeOwnerAdmission::resolveCollaborator($this->postpaid, ResolvePostpaidInvoicing::class)->payloadForInvoice(snapshot: $snapshot),
            );
        });
    }
}
