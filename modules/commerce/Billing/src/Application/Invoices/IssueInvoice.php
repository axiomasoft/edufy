<?php

declare(strict_types=1);

namespace Billing\Application\Invoices;

use Billing\Domain\Enums\InvoiceStatus;
use Billing\Domain\LegacyMorphTypes;
use Billing\Domain\Models\Invoice;
use Edufy\Kernel\StateMachine\StateMachinePort;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\Composition\RuntimeOwnerAdmission;
use LogicException;

final readonly class IssueInvoice
{
    public function __construct(
        private StateMachinePort|false|null $machines = null,
        private TenantContext|false|null $tenant = null,
        private ResolvePostpaidInvoicing|false|null $postpaid = null,
    ) {}

    /**
     * @param  list<array<string, mixed>>  $items
     */
    public function execute(
        string $schoolId,
        string $amount,
        array $items,
        ?string $dueAt = null,
        ?string $actorId = null,
    ): string {
        RuntimeOwnerAdmission::requireFor('commerce.application.invoices.issueinvoice.execute', 'commerce');

        return RuntimeOwnerAdmission::resolveCollaborator($this->tenant, TenantContext::class)->runFor(TenantKey::platform(), function () use ($schoolId, $amount, $items, $dueAt, $actorId): string {
            $invoice = Invoice::query()->create([
                'customer_type' => LegacyMorphTypes::SCHOOL,
                'customer_id' => $schoolId,
                'status' => InvoiceStatus::Draft->value,
                'amount' => $amount,
                'items' => $items,
                'due_at' => $dueAt,
            ]);

            $invoiceId = $invoice->getKey();
            if (! is_string($invoiceId)) {
                throw new LogicException('Invoice identifier must be a UUID string.');
            }

            RuntimeOwnerAdmission::resolveCollaborator($this->machines, StateMachinePort::class)->fire(
                edge: 'invoice.issue',
                subjectType: 'invoice',
                subjectId: $invoiceId,
                actorId: $actorId,
                payload: RuntimeOwnerAdmission::resolveCollaborator($this->postpaid, ResolvePostpaidInvoicing::class)->payloadForSchool(schoolId: $schoolId),
            );

            return $invoiceId;
        });
    }
}
