<?php

declare(strict_types=1);

namespace Billing\Application\Invoices;

use Billing\Domain\Enums\InvoiceStatus;
use Billing\Domain\Models\Invoice;
use LogicException;
use Edufy\Kernel\StateMachine\StateMachinePort;
use Edufy\Kernel\Tenancy\TenantContext;
use SchoolOrg\Domain\Models\School;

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
        \Billing\Infrastructure\Composition\OwnerAdmission::require('commerce.application.invoices.issueinvoice.execute');
        return \Billing\Infrastructure\Composition\OwnerAdmission::resolve($this->tenant, TenantContext::class)->runPlatform(function () use ($schoolId, $amount, $items, $dueAt, $actorId): string {
            $invoice = Invoice::query()->create([
                'customer_type' => (new School)->getMorphClass(),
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

            \Billing\Infrastructure\Composition\OwnerAdmission::resolve($this->machines, \Edufy\Kernel\StateMachine\StateMachinePort::class)->fire(
                edge: 'invoice.issue',
                subjectType: 'invoice',
                subjectId: $invoiceId,
                actorId: $actorId,
                payload: \Billing\Infrastructure\Composition\OwnerAdmission::resolve($this->postpaid, \Billing\Application\Invoices\ResolvePostpaidInvoicing::class)->payloadForSchool(schoolId: $schoolId),
            );

            return $invoiceId;
        });
    }
}
