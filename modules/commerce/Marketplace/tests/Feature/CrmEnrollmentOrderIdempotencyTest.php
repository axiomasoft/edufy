<?php

declare(strict_types=1);

use Billing\Contracts\Payments\CheckoutPaymentRequest;
use Edufy\Kernel\Events\EventEnvelopeData;
use Edufy\Kernel\Events\EventRegistry;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Testing\CommittedDatabase;
use Edufy\Testing\ServiceTestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Marketplace\Application\Crm\EnrollmentActivatedConsumer;
use Marketplace\Application\Ports\Billing\CrmInvoicePort;

final class CrmEnrollmentOrderIdempotencyTest extends ServiceTestCase
{
    use CommittedDatabase;

    public function test_retry_after_commerce_failure_and_a_crash_after_billium_creation(): void
    {
        $port = new class implements CrmInvoicePort
        {
            public string $draftId;
            public int $draftAttempts = 0;
            public array $invoiceRequests = [];
            public array $invoices = [];

            public function createDraft(string $schoolId, string $paidServiceRef): string
            {
                if (++$this->draftAttempts === 1) {
                    throw new CapabilityUnavailable('commerce.crm.order', 'commerce', 'wire:unavailable:not_applied');
                }

                return $this->draftId;
            }

            public function quoteDraft(string $draftId): array
            {
                return ['amountMinor' => 1000, 'currency' => 'RUB', 'taxMinor' => 0, 'lines' => [
                    ['id' => 'line', 'component' => 'edufy.lesson:paid', 'name' => 'Lesson', 'quantity' => 1, 'total' => 1000, 'tax' => 0],
                ]];
            }

            public function issue(CheckoutPaymentRequest $request): string
            {
                $this->invoiceRequests[] = $request;
                $invoice = $this->invoices[$request->paymentReference] ??= 'legal:'.$request->paymentReference;
                if (count($this->invoiceRequests) === 1) {
                    throw new RuntimeException('worker stopped after Billium issued the invoice');
                }

                return $invoice;
            }
        };
        $port->draftId = (string) Str::uuid7();
        $this->app->instance(CrmInvoicePort::class, $port);
        $schoolId = (string) Str::uuid7();
        $payload = ['school_id' => $schoolId, 'paid_service_ref' => 'edufy.lesson:paid'];
        foreach (['enrollment_request_id', 'enrollment_id', 'student_id', 'vault_folder_node_id', 'order_operation_id', 'invoice_operation_id'] as $key) {
            $payload[$key] = (string) Str::uuid7();
        }
        $event = new EventEnvelopeData((string) Str::uuid7(), EnrollmentActivatedConsumer::EVENT, 1, new DateTimeImmutable,
            $schoolId, ['type' => 'system', 'id' => null], $payload);
        $handle = app(EventRegistry::class)->subscriber(EnrollmentActivatedConsumer::CONSUMER_KEY);

        app(TenantContext::class)->runFor(new TenantKey('school', $schoolId), function () use ($handle, $event, $payload, $port): void {
            $orders = DB::table('mkt_crm_enrollment_orders')->where('enrollment_request_id', $payload['enrollment_request_id']);
            DB::transaction(fn () => $handle($event));
            self::assertSame('pending', $orders->value('status'));
            self::assertSame(0, $port->draftAttempts);

            try {
                $handle($event);
                self::fail('Expected Commerce to be unavailable.');
            } catch (CapabilityUnavailable) {
                self::assertNull($orders->value('order_id'));
            }
            try {
                $handle($event);
                self::fail('Expected a crash after invoice issuance.');
            } catch (RuntimeException $error) {
                self::assertSame('worker stopped after Billium issued the invoice', $error->getMessage());
            }
            self::assertSame('draft', $orders->value('status'));
            self::assertSame($port->draftId, $orders->value('order_id'));
            self::assertNull($orders->value('invoice_ref'));

            $handle($event);
            $handle($event);
            self::assertCount(1, $port->invoices);
            self::assertSame(2, $port->draftAttempts);
            self::assertCount(2, $port->invoiceRequests);
            self::assertEquals($port->invoiceRequests[0], $port->invoiceRequests[1]);
            self::assertSame($payload['invoice_operation_id'], $port->invoiceRequests[1]->paymentReference);
            self::assertSame($payload['order_operation_id'], $orders->value('order_operation_id'));
            self::assertSame('legal:'.$payload['invoice_operation_id'], $orders->value('invoice_ref'));
            self::assertSame('invoiced', $orders->value('status'));
        });
    }
}
