<?php

declare(strict_types=1);

namespace Marketplace\Application\Crm;

use Billing\Contracts\Payments\CheckoutPaymentRequest;
use DateTimeImmutable;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Support\Facades\DB;
use LogicException;
use Marketplace\Application\Ports\Billing\CrmInvoicePort;
use Throwable;

final readonly class CreateDraftOrderFromEnrollment
{
    public function __construct(private CrmInvoicePort $invoices, private TenantContext $tenant) {}

    /** @param array{enrollment_request_id: string, school_id: string, order_operation_id: string, invoice_operation_id: string, paid_service_ref: string} $payload */
    public function record(array $payload, DateTimeImmutable $activatedAt): void
    {
        $this->tenant->assertKey(new TenantKey('school', $payload['school_id']));
        DB::transaction(function () use ($payload, $activatedAt): void {
            $pinned = [
                'enrollment_request_id' => $payload['enrollment_request_id'],
                'scope_id' => $payload['school_id'],
                'order_operation_id' => $payload['order_operation_id'],
                'invoice_operation_id' => $payload['invoice_operation_id'],
                'paid_service_ref' => $payload['paid_service_ref'],
            ];
            DB::table('mkt_crm_enrollment_orders')->insertOrIgnore($pinned + ['enrolled_at' => $activatedAt, 'status' => 'pending']);
            $row = DB::table('mkt_crm_enrollment_orders')->where('enrollment_request_id', $payload['enrollment_request_id'])->lockForUpdate()->sole();
            foreach ($pinned as $key => $value) {
                if ($row->{$key} !== $value) {
                    throw new LogicException('Enrollment event conflicts with retained order custody.');
                }
            }
        });
    }

    public function execute(string $schoolId, string $requestId): string
    {
        if (DB::transactionLevel() !== 0) {
            throw new LogicException('CRM invoicing requires no enclosing transaction.');
        }
        $this->tenant->assertKey(new TenantKey('school', $schoolId));
        $saga = DB::table('mkt_crm_enrollment_orders')->where(['enrollment_request_id' => $requestId, 'scope_id' => $schoolId]);
        $row = DB::transaction(function () use ($saga, $schoolId): object {
            $row = $saga->clone()->lockForUpdate()->sole();
            if ($row->order_id === null) {
                // Commerz drafts have no native idempotency key. The cart and its pinned operation commit together.
                $row->order_id = $this->invoices->createDraft($schoolId, $row->paid_service_ref);
                $saga->update(['order_id' => $row->order_id, 'status' => 'draft']);
            }

            return $row;
        });
        if ($row->invoice_ref !== null) {
            return $row->invoice_ref;
        }

        if ($row->invoice_input === null) {
            $quote = $this->invoices->quoteDraft($row->order_id);
            $saga->clone()->whereNull('invoice_input')->update(['invoice_input' => json_encode($quote, JSON_THROW_ON_ERROR)]);
            $row->invoice_input = $saga->value('invoice_input');
        }

        $quote = json_decode($row->invoice_input, true, flags: JSON_THROW_ON_ERROR);
        $reference = $this->invoices->issue(new CheckoutPaymentRequest(
            paymentReference: $row->invoice_operation_id,
            orderRef: 'cart:'.$row->order_id,
            orderNumber: $row->order_operation_id,
            amountMinor: $quote['amountMinor'],
            currency: $quote['currency'],
            customerRef: 'school:'.$schoolId,
            placedAt: new DateTimeImmutable($row->enrolled_at),
            taxMinor: $quote['taxMinor'],
            lines: $quote['lines'],
        ));
        $saga->clone()->whereNull('invoice_ref')->update(['invoice_ref' => $reference, 'status' => 'invoiced']);
        if ($saga->value('invoice_ref') !== $reference) {
            throw new LogicException('Billium returned conflicting invoice references for the same operation.');
        }

        return $reference;
    }

    public function resumePending(): void
    {
        $pending = DB::table('mkt_crm_enrollment_orders')->whereNull('invoice_ref');
        foreach ($pending->lazyById(column: 'enrollment_request_id') as $row) {
            try {
                $this->tenant->runFor(new TenantKey('school', $row->scope_id),
                    fn () => $this->execute($row->scope_id, $row->enrollment_request_id));
            } catch (Throwable $failure) {
                report($failure);
            }
        }
    }
}
