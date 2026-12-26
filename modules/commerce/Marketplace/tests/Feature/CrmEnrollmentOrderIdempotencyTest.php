<?php

declare(strict_types=1);

use Billing\Contracts\Payments\CheckoutPaymentRequest;
use Billing\Tests\Feature\BilliumCommerceScenario;
use Commerz\Identity\SellableRef;
use Commerz\Money\Money;
use Commerz\Ports\Sellables\Contracts\Sellables;
use Commerz\Ports\Sellables\Data\SellableSnapshot;
use Commerz\Ports\Sellables\Enums\SellableKind;
use Commerz\Schema\TableNames;
use Edufy\Kernel\Events\EventEnvelopeData;
use Edufy\Kernel\Events\EventRegistry;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Testing\ServiceTestCase;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Marketplace\Application\Crm\EnrollmentActivatedConsumer;
use Marketplace\Application\Ports\Billing\CrmInvoicePort;
use Marketplace\Database\Seeders\CommerzBaseStoresSeeder;
use Marketplace\Domain\Models\SchoolPortal;

require_once dirname(__DIR__, 3).'/Billing/tests/Feature/BilliumCutoverProductionBindingTest.php';

final class CrmEnrollmentOrderIdempotencyTest extends ServiceTestCase
{
    use BilliumCommerceScenario;

    public function createApplication(): Application
    {
        $previous = getenv('COMMERZ_DB_CONNECTION');
        putenv('COMMERZ_DB_CONNECTION=pgsql');
        try {
            return parent::createApplication();
        } finally {
            putenv($previous === false ? 'COMMERZ_DB_CONNECTION' : 'COMMERZ_DB_CONNECTION='.$previous);
        }
    }

    public function test_replays_real_draft_and_rust_invoice_reference_after_both_owner_commits(): void
    {
        $school = (string) Str::uuid7();
        $actor = $this->seedSchoolProfile($school);

        $sellable = SellableRef::of('edufy.lesson', 'paid');
        $item = new SellableSnapshot($sellable, 'Lesson', 'lesson', SellableKind::Digital, false, basePrice: Money::of('10.00', 'RUB'));
        $catalog = $this->createStub(Sellables::class);
        $catalog->method('resolve')->willReturn($item);
        $catalog->method('resolveMany')->willReturn([(string) $sellable => $item]);
        $this->app->instance(Sellables::class, $catalog);
        // Keep the host saga on commerce and the Commerz transaction on a second PDO.
        self::assertSame('pgsql', app(TableNames::class)->connection());
        self::assertNotSame(DB::connection('pgsql')->getPdo(), DB::connection('commerce')->getPdo());

        $real = app(CrmInvoicePort::class);
        $issuedInvoices = [];
        $port = new class($real, $issuedInvoices) implements CrmInvoicePort
        {
            private int $drafts = 0;

            private int $invoices = 0;

            public function __construct(private readonly CrmInvoicePort $real, private array &$issued) {}

            public function createDraft(string $schoolId, string $paidServiceRef, string $operationId): string
            {
                CrmEnrollmentOrderIdempotencyTest::assertSame(0, DB::transactionLevel());
                $id = $this->real->createDraft($schoolId, $paidServiceRef, $operationId);
                if (++$this->drafts === 1) {
                    throw new RuntimeException('worker stopped after Commerz committed the draft');
                }

                return $id;
            }

            public function quoteDraft(string $draftId): array
            {
                return $this->real->quoteDraft($draftId);
            }

            public function issue(CheckoutPaymentRequest $request): string
            {
                CrmEnrollmentOrderIdempotencyTest::assertSame(0, DB::transactionLevel());
                $ref = 'legal:'.$request->paymentReference;
                $this->issued[$request->paymentReference] ??= $ref;
                if (++$this->invoices === 1) {
                    throw new RuntimeException('worker stopped after Billium retained the invoice PDF');
                }

                return $this->issued[$request->paymentReference];
            }
        };
        $this->app->instance(CrmInvoicePort::class, $port);
        $payload = ['school_id' => $school, 'paid_service_ref' => (string) $sellable];
        foreach (['enrollment_request_id', 'enrollment_id', 'student_id', 'vault_folder_node_id', 'order_operation_id', 'invoice_operation_id'] as $key) {
            $payload[$key] = (string) Str::uuid7();
        }
        $event = new EventEnvelopeData((string) Str::uuid7(), EnrollmentActivatedConsumer::EVENT, 1, new DateTimeImmutable,
            $school, ['type' => 'system', 'id' => null], $payload);
        $handle = app(EventRegistry::class)->subscriber(EnrollmentActivatedConsumer::CONSUMER_KEY);

        app(TenantContext::class)->runFor(new TenantKey('school', $school), function () use ($handle, $event, $payload, $school, &$issuedInvoices): void {
            $saga = DB::table('mkt_crm_enrollment_orders')->where('enrollment_request_id', $payload['enrollment_request_id']);
            $carts = DB::connection('pgsql')->table('cmz_carts')->where(['customer_ref' => 'school:'.$school, 'kind' => 'draft']);
            DB::transaction(fn () => $handle($event));
            self::assertSame('pending', $saga->sole()->status);
            self::assertSame(0, $carts->count());

            $this->assertThrows(fn () => $handle($event), RuntimeException::class, 'worker stopped after Commerz committed the draft');
            $cart = $carts->sole();
            self::assertNull($saga->sole()->order_id);
            self::assertSame(1, DB::connection('pgsql')->table('cmz_operation_receipts')->where([
                'scope' => 'edufy.crm_enrollment_draft', 'key' => $payload['order_operation_id'],
            ])->delete());

            $this->assertThrows(fn () => $handle($event), RuntimeException::class, 'worker stopped after Billium retained the invoice PDF');
            $local = $saga->sole();
            self::assertSame($cart->id, $local->order_id);
            self::assertSame('draft', $local->status);
            self::assertNull($local->invoice_ref);

            $handle($event);
            $handle($event);
            self::assertSame($cart->id, $carts->sole()->id);
            self::assertCount(1, $issuedInvoices);
            self::assertSame('legal:'.$payload['invoice_operation_id'], $saga->sole()->invoice_ref);
            self::assertSame('invoiced', $saga->sole()->status);
        });
    }

    private function seedSchoolProfile(string $school): string
    {
        $this->startFinancialSession('seller:school:'.$school);
        $actor = $this->canonicalActor();
        $this->app->call([new CommerzBaseStoresSeeder, 'run']);
        $channel = DB::connection('pgsql')->table('cmz_channels')->where('code', 'b2b_procurement')->sole();
        app(TenantContext::class)->runFor(new TenantKey('school', $school), fn () => SchoolPortal::query()->create([
            'school_id' => $school, 'store_id' => $channel->store_id, 'channel_id' => $channel->id, 'slug' => 'crm-'.$school, 'status' => 'active',
        ]));
        $entity = (string) Str::uuid7();
        DB::table('bil_legal_entities')->insert(['id' => $entity, 'owner_type' => 'school', 'owner_id' => $school,
            'entity_kind' => 'nonprofit_edu', 'legal_name' => 'Test School', 'legal_address' => 'Moscow',
            'inn' => '7701234567', 'kpp' => '770101001', 'tax_regime' => 'usn_6', 'status' => 'verified',
            'verified_by' => $actor, 'verified_at' => now()]);
        DB::table('bil_billing_profiles')->insert(['id' => (string) Str::uuid7(), 'legal_entity_id' => $entity,
            'billium_account_ref' => 'acct:school:'.$school, 'contact_email' => 'school@example.test',
            'account_kind' => 'bank_settlement', 'account_number' => '40702810000000000001', 'bik' => '044525225']);

        return $actor;
    }
}
