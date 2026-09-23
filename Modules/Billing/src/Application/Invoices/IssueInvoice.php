<?php

declare(strict_types=1);

namespace Billing\Application\Invoices;

use Billing\Domain\Enums\InvoiceStatus;
use Billing\Domain\Models\Invoice;
use LogicException;
use Platform\Contracts\StateMachinePort;
use Platform\Contracts\TenantContext;
use SchoolOrg\Domain\Models\School;

final readonly class IssueInvoice
{
    public function __construct(
        private StateMachinePort $machines,
        private TenantContext $tenant,
        private ResolvePostpaidInvoicing $postpaid,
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
        return $this->tenant->runPlatform(function () use ($schoolId, $amount, $items, $dueAt, $actorId): string {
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

            $this->machines->fire(
                edge: 'invoice.issue',
                subjectType: 'invoice',
                subjectId: $invoiceId,
                actorId: $actorId,
                payload: $this->postpaid->payloadForSchool(schoolId: $schoolId),
            );

            return $invoiceId;
        });
    }
}
