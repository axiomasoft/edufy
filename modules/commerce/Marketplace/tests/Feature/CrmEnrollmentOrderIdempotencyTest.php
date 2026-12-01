<?php

declare(strict_types=1);

use Billing\Contracts\Payments\CheckoutPaymentRequest;
use Billing\Database\Seeders\BilliumDocumentProfilesSeeder;
use Billing\Tests\Feature\BilliumCommerceScenario;
use Billium\Core\Contracts\Runtime\CallerContext;
use Billium\Core\Data\Runtime\Caller;
use Billium\Documents\Contracts\DocumentProfileRegistry;
use Billium\Documents\Contracts\DocumentSeriesRegistry;
use Billium\Documents\Contracts\LegalDocumentQueries;
use Billium\Documents\Data\DocumentScope;
use Billium\Documents\Enums\LegalDocumentStatus;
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
use Edufy\Tools\Testing\OwnerApplications;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Marketplace\Application\Crm\EnrollmentActivatedConsumer;
use Marketplace\Application\Ports\Billing\CrmInvoicePort;
use Marketplace\Database\Seeders\CommerzBaseStoresSeeder;
use Marketplace\Domain\Models\SchoolPortal;

require_once dirname(__DIR__, 3).'/Billing/tests/Feature/BilliumCutoverProductionBindingTest.php';
require_once dirname(__DIR__, 5).'/tools/testing/OwnerApplications.php';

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

    public function test_replays_real_draft_and_retained_billium_pdf_after_both_owner_commits(): void
    {
        $school = (string) Str::uuid7();
        $actor = $this->seedFinancialSession($school);
        $files = new OwnerApplications;
        $secret = bin2hex(random_bytes(24));
        $actorCredential = bin2hex(random_bytes(24));
        $fixture = 'modules/files/Files/tests/Fixtures/school-crm.php';
        $url = $files->serve('files', [[
            'caller' => 'commerce', 'sha256' => hash('sha256', $secret), 'testing' => true,
            'operations' => ['files.documents.store_immutable', 'files.documents.issue_read_grant'],
        ]], ['P93_FILES_ACTORS' => json_encode(['credentials' => [$actorCredential => $actor]], JSON_THROW_ON_ERROR)], router: $fixture);
        $this->beforeApplicationDestroyed(static fn () => $files->stop());
        foreach (['COMMERCE_FILES_URL' => $url, 'COMMERCE_FILES_CREDENTIAL' => $secret, 'COMMERCE_FILES_ACTOR_CREDENTIAL' => $actorCredential] as $name => $value) {
            $previous = getenv($name);
            putenv($name.'='.$value);
            $this->beforeApplicationDestroyed(static fn () => putenv($previous === false ? $name : $name.'='.$previous));
        }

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
        $port = new class($real) implements CrmInvoicePort
        {
            private int $drafts = 0;

            private int $invoices = 0;

            public function __construct(private readonly CrmInvoicePort $real) {}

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
                $reference = $this->real->issue($request);
                if (++$this->invoices === 1) {
                    throw new RuntimeException('worker stopped after Billium retained the invoice PDF');
                }

                return $reference;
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

        app(TenantContext::class)->runFor(new TenantKey('school', $school), function () use ($handle, $event, $payload, $files, $fixture, $school): void {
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
            $reference = 'legal:'.$payload['invoice_operation_id'];
            $scope = new DocumentScope($this->caller->sellerRef, 'test');
            $ledgerInvoices = DB::connection('pgsql')->table('billium_invoice')->where('seller_ref', $scope->sellerRef)
                ->where('billing_account_ref', 'acct:school:'.$school);
            $invoice = app(LegalDocumentQueries::class)->find($scope, $reference);
            $ledgerInvoice = $ledgerInvoices->sole();
            self::assertSame('invoice:'.$payload['invoice_operation_id'], $ledgerInvoice->invoice_ref);
            self::assertSame(LegalDocumentStatus::Issued, $invoice->status);
            self::assertSame(1000, $invoice->totalMinor);
            $pdfs = $files->run('files', $fixture, ['action' => 'billing_pdfs', 'school' => $school]);
            self::assertCount(1, $pdfs);
            self::assertSame('application/pdf', $pdfs[0]['mime']);
            self::assertTrue($pdfs[0]['bytes_present']);
            self::assertGreaterThanOrEqual((int) $event->occurredAt->format('Y') + 6, (int) substr($pdfs[0]['hold_until'], 0, 4));

            $handle($event);
            $handle($event);
            self::assertSame($cart->id, $carts->sole()->id);
            self::assertEquals($ledgerInvoice, $ledgerInvoices->sole());
            self::assertEquals($invoice, app(LegalDocumentQueries::class)->find($scope, $reference));
            self::assertSame($pdfs, $files->run('files', $fixture, ['action' => 'billing_pdfs', 'school' => $school]));
            self::assertSame($reference, $saga->sole()->invoice_ref);
            self::assertSame('invoiced', $saga->sole()->status);
        });
    }

    private function seedFinancialSession(string $school): string
    {
        $this->startFinancialSession('seller:school:'.$school, (string) getenv('EDUFY_TEST_OWNER_PASSWORD'));
        $actor = $this->canonicalActor();
        config([
            'edufy-billing-host.execution.callback_seller' => $this->caller->sellerRef,
            'edufy-billing-host.execution.callback_namespace' => 'checkout',
        ]);
        $caller = new Caller($this->caller->sellerRef, 'test', $this->caller->installationRef, $actor, ['standalone-billium'], ['checkout']);
        $this->app->instance(CallerContext::class, new readonly class($caller) implements CallerContext
        {
            public function __construct(private Caller $caller) {}

            public function current(): Caller
            {
                return $this->caller;
            }

            public function relayCaller(): Caller
            {
                return $this->caller;
            }
        });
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
        app(BilliumDocumentProfilesSeeder::class)->register(app(DocumentProfileRegistry::class), app(DocumentSeriesRegistry::class),
            new DocumentScope($caller->sellerRef, 'test'), [
                'legalName' => 'Checkout merchant', 'taxId' => '7701234567', 'legalAddress' => 'Moscow',
                'bankName' => 'Settlement bank', 'bik' => '044525225', 'accountNumber' => '40702810000000000001',
                'corrAccount' => '30101810000000000001', 'taxRegime' => 'usn_6', 'exemptionGround' => 'nk_rf_art_145_usn_threshold',
            ], 1, now()->format('Y'));

        return $actor;
    }
}
