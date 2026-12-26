<?php

declare(strict_types=1);

namespace Marketplace\Tests\Feature;

use Billing\Contracts\CommerceFulfillmentPort;
use Billing\Contracts\Payments\BillingPaymentPort;
use Billing\Contracts\Payments\CheckoutPaymentRequest;
use Billing\Contracts\Payments\CheckoutPaymentStatus;
use Billing\Contracts\Payments\CheckoutRefundRequest;
use Billing\Contracts\Payments\CheckoutRefundStatus;
use Billing\Contracts\Segments\CanonicalRef;
use Billing\Database\Seeders\BilliumDocumentProfilesSeeder;
use Billing\Infrastructure\Billium\Fiscal\EdufyFiscalPolicySelector;
use Billing\Infrastructure\Contracts\BilliumPaymentAdapter;
use Billing\Tests\Feature\BilliumCommerceScenario;
use Billing\Tests\Feature\TarifflerP61Fixture;
use Billium\Contracts\Data\Currency as BilliumCurrency;
use Billium\Contracts\Data\Money as BilliumMoney;
use Billium\Core\Configuration\BilliumOptions;
use Billium\Core\Contracts\Runner\OperationRunner;
use Billium\Core\Contracts\Runner\TransactionContext;
use Billium\Core\Contracts\Runtime\CallerContext;
use Billium\Core\Data\Runner\OperationSpec;
use Billium\Core\Data\Runtime\Caller;
use Billium\Core\Data\Runtime\FinancialScope;
use Billium\Core\Enums\Modules\ModuleOperationClass;
use Billium\Core\Enums\Runtime\FinancialMode;
use Billium\Documents\Contracts\DocumentProfileRegistry;
use Billium\Documents\Contracts\DocumentSeriesRegistry;
use Billium\Documents\Contracts\DocumentStorage;
use Billium\Documents\Contracts\LegalDocumentQueries;
use Billium\Documents\Data\DocumentScope;
use Billium\Documents\Data\StoredBlob;
use Billium\Documents\Data\TemporaryBlobGrant;
use Billium\Documents\Enums\DocumentType;
use Billium\Documents\Enums\LegalDocumentStatus;
use Billium\Execution\Contracts\ExecutionStore;
use Billium\Execution\Contracts\Fiscal\FiscalOrchestrator;
use Billium\Execution\Contracts\RootPaymentCommands;
use Billium\Execution\Data\CapabilityDetails;
use Billium\Execution\Data\CapabilitySnapshot;
use Billium\Execution\Data\DispatchRequest;
use Billium\Execution\Data\ExecutionScope;
use Billium\Execution\Data\FrozenBinding;
use Billium\Execution\Data\MerchantRevision;
use Billium\Execution\Data\MerchantRevisionPolicy;
use Billium\Execution\Data\OriginDecision;
use Billium\Execution\Data\SecretRef;
use Billium\Execution\Enums\CaptureMode;
use Billium\Execution\Enums\EffectKind;
use Billium\Execution\Enums\Fiscal\FiscalIntentState;
use Billium\Execution\Enums\Fiscal\FiscalOperationKind;
use Billium\Execution\Enums\NamespaceState;
use Billium\Execution\Enums\ProviderEvidenceMode;
use Billium\Execution\Enums\QualificationMode;
use Billium\Execution\Internal\Authority\AuthorityClaims;
use Billium\Execution\Internal\Identity\PaymentIdentity;
use Billium\Execution\Internal\Merchants\DatabaseMerchantRegistry;
use Billium\Ledger\Contracts\Ledger;
use Billium\Ledger\Contracts\LedgerQueries;
use Billium\Ledger\Data\Invoices\CreateInvoice;
use Billium\Ledger\Data\Invoices\InvoiceLineInput;
use Billium\Ledger\Data\Invoices\IssueInvoice;
use Billium\Ledger\Data\Obligations\RecordObligation;
use Billium\Ledger\Data\Runtime\BillingAccountScope;
use Billium\Platform\Data\Installation\PlatformReceipt;
use Commerz\B2b\Approvals\Contracts\ApprovalFlows;
use Commerz\B2b\Approvals\Data\ApproveFlow;
use Commerz\B2b\Approvals\Data\InitiateApprovalFlow;
use Commerz\B2b\Approvals\Enums\ApprovalStatus;
use Commerz\B2b\Quotes\Contracts\B2bQuotes;
use Commerz\B2b\Quotes\Data\ConvertQuoteToOrder;
use Commerz\B2b\Quotes\Data\PublishNegotiatedQuote;
use Commerz\B2b\Quotes\Data\QuoteRequestLineInput;
use Commerz\B2b\Quotes\Data\StageQuote;
use Commerz\B2b\Quotes\Data\SubmitQuoteRequest;
use Commerz\Context\CommerceContext;
use Commerz\Context\Contracts\ContextResolver;
use Commerz\Identity\ActorRef;
use Commerz\Identity\CustomerRef;
use Commerz\Identity\SellableRef;
use Commerz\Identity\SellerRef;
use Commerz\Money\Money;
use Commerz\Outbox\Data\IntegrationEvent;
use Commerz\Ports\Customers\Contracts\CustomerDirectory;
use Commerz\Ports\Customers\Data\CustomerProfile;
use Commerz\Ports\Delivery\Data\Address;
use Commerz\Ports\Sellables\Contracts\Sellables;
use Commerz\Ports\Sellables\Data\SellableSnapshot;
use Commerz\Ports\Sellables\Enums\SellableKind;
use Commerz\Ports\Stock\Contracts\StockAvailability;
use Commerz\Ports\Stock\Contracts\StockReservations;
use Commerz\Ports\Stock\Internal\UnlimitedStock;
use Commerz\Sales\Carts\Contracts\Carts;
use Commerz\Sales\Carts\Data\AddCartLine;
use Commerz\Sales\Carts\Data\CreateCart;
use Commerz\Sales\Carts\Data\SetCartAddress;
use Commerz\Sales\Carts\Enums\AddressRole;
use Commerz\Sales\Checkout\Contracts\Checkout;
use Commerz\Sales\Checkout\Data\PlacedOrderGroup;
use Commerz\Sales\Checkout\Data\PlaceOrder;
use Commerz\Sales\Gateways\Exceptions\PaymentDeclined;
use Commerz\Sales\Orders\Data\OrderView;
use Commerz\Sales\Payments\Contracts\Payments;
use Commerz\Sales\Payments\Data\InitiatePayment;
use Commerz\Sales\Payments\Exceptions\PaymentOutcomeUnknown;
use Commerz\Sales\Refunds\Contracts\Refunds;
use Commerz\Sales\Refunds\Data\IssueRefund;
use Commerz\Sales\Refunds\Data\ReconcileRefund;
use Commerz\Sales\Refunds\Data\RefundId;
use Commerz\Sales\Refunds\Enums\RefundStatus;
use Commerz\Sales\Refunds\Exceptions\RefundOutcomeUnknown;
use Commerz\Sales\Returns\Data\ReturnId;
use Commerz\Sellable\SellingPlan;
use Commerz\Subscriptions\Billing\Contracts\BillingSchedule;
use Commerz\Subscriptions\Billing\Enums\BillingCycleStatus;
use Commerz\Subscriptions\Lifecycle\Contracts\SubscriptionContracts;
use Commerz\Subscriptions\Lifecycle\Data\CreateSubscriptionContract;
use Commerz\Subscriptions\Lifecycle\Data\SubscriptionLineInput;
use DateTimeImmutable;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Testing\OwnerRuntimeFixture;
use Edufy\Testing\ServiceTestCase;
use Edufy\Wire\Contracts\SchemaValidator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Marketplace\Contracts\Purchase\PurchaseAdmissionDecision;
use Marketplace\Contracts\Purchase\PurchaseAdmissionPort;
use Marketplace\Database\Seeders\CommerzBaseStoresSeeder;
use Marketplace\Domain\Market\Models\MktAuthorProfile;
use Marketplace\Domain\Market\Models\MktListing;
use Marketplace\Infrastructure\Commerz\B2b\B2bHierarchySyncService;
use Marketplace\Infrastructure\Commerz\Fulfillment\UnsupportedSellableFulfillmentTypeException;
use Marketplace\Infrastructure\Commerz\Gateways\BilliumPaymentGateway;
use Marketplace\Infrastructure\Commerz\Outbox\BilliumPaymentOutcomeToCommerzBridge;
use Marketplace\Infrastructure\Commerz\Outbox\EdufyCommerceOutboxConsumer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use Tariffler\Core\Data\Ref;
use Tariffler\Quotas\Funding\GrantLedger;
use Tariffler\Quotas\Storage\QuotaStore;

require_once dirname(__DIR__, 3).'/Billing/tests/Feature/TarifflerCatalogAndAuthorityTest.php';

require_once dirname(__DIR__, 3).'/Billing/tests/Feature/BilliumCutoverProductionBindingTest.php';

final class CommerzBilliumTarifflerEndToEndTest extends ServiceTestCase
{
    use BilliumCommerceScenario;

    private string $adminConnection;

    private bool $financialSession = false;

    private TarifflerP61Fixture $world;

    private CommerceContext $context;

    private BillingPaymentPort&MockObject $processor;

    private array $snapshots = [];

    private array $captured = [];

    private int $charges = 0;

    private bool $loseChargeResponse = false;

    protected function setUp(): void
    {
        parent::setUp();
        $this->adminConnection = DB::getDefaultConnection();
        $this->world = new TarifflerP61Fixture;
        $this->world->install();
        $this->app->call([new CommerzBaseStoresSeeder, 'run']);
        $this->canonicalUser($this->world->actor);
        $stock = new UnlimitedStock;
        $this->app->instance(StockAvailability::class, $stock);
        $this->app->instance(StockReservations::class, $stock);
        $buyer = CustomerRef::fromString(CanonicalRef::commerzUserRef($this->world->actor));
        $this->context = app(ContextResolver::class)->resolve()->withCustomer($buyer);
        $directory = $this->createStub(CustomerDirectory::class);
        $directory->method('find')->willReturn(new CustomerProfile($buyer, [], 'buyer@example.test', 'Buyer'));
        $this->app->instance(CustomerDirectory::class, $directory);
        $admission = $this->createStub(PurchaseAdmissionPort::class);
        $admission->method('admit')->willReturn(new PurchaseAdmissionDecision(true));
        $this->app->instance(PurchaseAdmissionPort::class, $admission);

        // These are catalog inputs. Sales still quotes, splits, persists and emits its own integration events.
        $catalog = $this->createStub(Sellables::class);
        $catalog->method('resolve')->willReturnCallback(fn ($ref) => $this->snapshots[(string) $ref]);
        $catalog->method('resolveMany')->willReturnCallback(fn ($refs) => array_intersect_key($this->snapshots, array_flip(array_map(strval(...), $refs))));
        $this->app->instance(Sellables::class, $catalog);
        $this->processor = $this->createMock(BillingPaymentPort::class);
        $this->processor->method('findPaymentByReference')->willReturnCallback(fn ($ref) => $this->captured[$ref] ?? null);
        $this->processor->method('initiateAcquiringPayment')->willReturnCallback(function (CheckoutPaymentRequest $r) {
            self::assertSame(0, DB::transactionLevel());
            self::assertSame($r->amountMinor, (int) DB::table('mkt_payment_group_allocations')
                ->where('payment_group_ref', $r->paymentReference)->sum('allocated_minor'));
            $this->charges++;
            if ($this->financialSession) {
                $scope = new BillingAccountScope($this->caller->sellerRef, 'test', 'acct:'.$this->world->actor);
                $key = $r->paymentReference;
                $ledger = app(Ledger::class);
                $lines = [];
                foreach ($r->lines as $item) {
                    $debt = 'debt:'.$key.':'.$item['id'];
                    $ledger->recordObligation(new RecordObligation('record:'.$debt, $scope, $debt, 'checkout:'.$debt,
                        $r->customerRef, $item['component'], new BilliumMoney($item['total'], BilliumCurrency::of($r->currency)),
                        'sha256:'.hash('sha256', $debt)))->orThrow();
                    $lines[] = new InvoiceLineInput($debt, $item['tax'], ['orderLineId' => $item['id']]);
                }
                $ledger->createInvoice(new CreateInvoice('draft:'.$key, $scope, 'invoice:'.$key, $r->customerRef, $lines))->orThrow();
                $ledger->issueInvoice(new IssueInvoice('issue:'.$key, $scope, 'invoice:'.$key))->orThrow();
            }
            $result = $this->captured[$r->paymentReference] = new CheckoutPaymentStatus('captured', 'psp:'.$r->paymentReference,
                $r->currency, capturedMinor: $r->amountMinor);
            if ($this->loseChargeResponse) {
                $this->loseChargeResponse = false;
                throw new \RuntimeException('Response lost after capture');
            }

            return $result;
        });
        $this->app->instance(BillingPaymentPort::class, $this->processor);
    }

    private function useCaller(Caller $caller): void
    {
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
    }

    private function canonicalUser(string $id): void
    {
        OwnerRuntimeFixture::seedIdentityUser(DB::connection($this->adminConnection), $id, 'Checkout test actor', $id.'@example.test');
    }

    private function listing(): MktListing
    {
        $id = (string) Str::uuid7();
        $this->canonicalUser($id);
        $author = MktAuthorProfile::factory()->create(['user_id' => $id]);

        return MktListing::factory()->create(['author_profile_id' => $author->id, 'price' => '5.00', 'commission_rate' => '0.2000']);
    }

    private function item(string $type = 'edufy.ai_pack', string $seller = 'platform', ?string $id = null): SellableRef
    {
        $ref = SellableRef::of($type, $id ?? (string) Str::uuid7());
        $facts = match ($type) {
            'edufy.ai_pack' => ['credits_minor' => 500, 'target_segment' => 'parent_family', 'expires_after_days' => 30],
            'edufy.tutor_pack' => ['seconds_total' => 3600, 'step_quantity' => 1],
            default => [],
        };
        $this->snapshots[(string) $ref] = new SellableSnapshot($ref, $ref->id, $type,
            $type === 'variant' ? SellableKind::Physical : SellableKind::Digital, $type === 'variant',
            options: $facts === [] ? [] : ['edufy.pack' => json_encode($facts, JSON_THROW_ON_ERROR)],
            basePrice: Money::of('5.00', 'RUB'), sellerRef: SellerRef::of('seller', $seller));

        return $ref;
    }

    private function cart(array $items): PlaceOrder
    {
        $carts = app(Carts::class);
        $cart = $carts->create(new CreateCart($this->context));
        foreach ($items as $item) {
            $carts->addLine(new AddCartLine($cart->id, $item, 1));
        }
        $carts->setAddress(new SetCartAddress($cart->id, AddressRole::Billing, new Address('RU', lines: ['Test address'])));
        if (array_filter($items, static fn ($ref) => $ref->type === 'variant')) {
            $carts->setAddress(new SetCartAddress($cart->id, AddressRole::Shipping, new Address('RU', city: 'Москва', lines: ['Test address'])));
        }

        return new PlaceOrder($cart->id, $carts->quote($cart->id)->total);
    }

    private function pay(OrderView $order): void
    {
        app(Payments::class)->initiate(new InitiatePayment($order->id, 'billium_acquiring'));
    }

    private function deliver(string $type, string $aggregate, int $copies = 1): void
    {
        $rows = DB::table('cmz_outbox_messages')->where(['type' => $type, 'aggregate_ref' => $aggregate])->orderBy('occurred_at')->get();
        self::assertNotEmpty($rows);
        $consumer = app(EdufyCommerceOutboxConsumer::class);
        foreach ($rows as $row) {
            $event = new IntegrationEvent($row->event_id, $row->type, $row->version, $row->aggregate_ref,
                json_decode($row->payload, true, flags: JSON_THROW_ON_ERROR), new DateTimeImmutable($row->occurred_at));
            for ($i = 0; $i < $copies; $i++) {
                app(TenantContext::class)->runFor(
                    TenantKey::platform(), fn () => $consumer->consume($event),
                );
            }
        }
    }

    private function paid(array $items): OrderView
    {
        $order = app(Checkout::class)->place($this->cart($items));
        $this->pay($order);
        $this->deliver('sales.payment_state_changed', 'order:'.$order->id->value, 2);

        return $order;
    }

    private function checkoutMerchant(ExecutionScope $scope): array
    {
        $driver = 'yookassa';
        $details = new CapabilityDetails('1', true, false, 'account', 86400, true, 'eventual', 86400,
            CaptureMode::None, false, true, true, true, true, true, true, false, false, false, false, true,
            'merchant-api', 'original-reference', 'qualified');
        $cap = new CapabilitySnapshot('cap-'.$driver, $driver, $driver.'.v1', '1', 'account', [EffectKind::Charge, EffectKind::Refund],
            ['RUB'], ProviderEvidenceMode::CumulativeSnapshot, false, true, false, false, true, true, true, null,
            QualificationMode::ProviderVerified, 'qualified', 'sha256:'.hash('sha256', $driver), $details);
        $m = new MerchantRevision('revision', $scope, 'account', $driver, $driver, $driver.'.v1', $cap->snapshotRef, $cap->digest,
            new SecretRef('secret://billing/merchant'), 'version', ['RUB'], $cap->digest, new DateTimeImmutable('2020-01-01T00:00:00Z'),
            new MerchantRevisionPolicy(new DateTimeImmutable('2020-01-01T00:00:00Z'), null, null, 'v1', 'hook', 'proof', '40702810000000000001', 'mandate'));
        $secret = json_encode(['shopId' => 'shop', 'secretKey' => 'fixture', 'atolGroup' => 'group',
            'atolLogin' => 'login', 'atolPassword' => 'pass', 'sno' => 'osn', 'companyEmail' => 'shop@example.org',
            'paymentAddress' => 'example.org'], JSON_THROW_ON_ERROR);
        $name = 'P73_MERCHANT_CREDENTIAL';
        foreach (['EDUFY_WIRE_CREDENTIAL_NAMES' => $name, $name => $secret] as $key => $value) {
            $prior = getenv($key);
            putenv($key.'='.$value);
            $this->beforeApplicationDestroyed(static fn () => putenv($prior === false ? $key : $key.'='.$prior));
        }
        foreach (['new', 'lookup', 'refund', 'inventory'] as $purpose) {
            $this->signedClaims('credential', [$m->scope, $m->revisionRef, $m->merchantAccountRef, $m->credentialVersionRef, $m->credentialRef->locator, $purpose],
                ['continuityProofRef' => 'proof-'.$purpose]);
            $this->signedClaims('material', [$m->credentialRef->locator, 'account', 'version', $purpose, 'proof-'.$purpose],
                ['credentialName' => $name, 'credentialDigest' => hash('sha256', $secret)]);
        }
        foreach ($cap->supportedEffects as $kind) {
            $this->signedClaims('qualification', [$m, $cap, $kind]);
        }

        return [$m, $cap];
    }

    private function registerDocumentProfiles(DocumentScope $scope, string $year): void
    {
        app(BilliumDocumentProfilesSeeder::class)->register(
            app(DocumentProfileRegistry::class), app(DocumentSeriesRegistry::class),
            $scope, ['legalName' => 'Checkout merchant', 'taxId' => '7701234567', 'legalAddress' => 'Moscow',
                'bankName' => 'Settlement bank', 'bik' => '044525225', 'accountNumber' => '40702810000000000001',
                'corrAccount' => '30101810000000000001', 'taxRegime' => 'usn_6', 'exemptionGround' => 'nk_rf_art_145_usn_threshold'], 1, $year);
    }

    /** Run the acquiring gateway and the Billium execution and fiscal workers against the provider HTTP boundary. */
    private function acquire(PlacedOrderGroup $group): void
    {
        DB::setDefaultConnection($this->adminConnection);
        $this->startFinancialSession('seller:school:'.$this->world->school);
        $scope = new ExecutionScope($this->caller->installationRef, $this->caller->sellerRef, 'test', 'checkout');
        $profile = 'standalone-billium';
        $caller = new Caller($scope->sellerRef, 'test', $scope->installationRef, $this->caller->actorRef,
            [$profile], ['checkout'], ['commerce.payments.reconcile']);
        $this->useCaller($caller);
        config(['edufy-billing-host.execution.callback_namespace' => 'checkout',
            'edufy-billing-host.execution.checkout_merchant_revision' => 'revision',
            'edufy-billing-host.execution.callback_seller' => $scope->sellerRef,
            'edufy-billing-host.default_seller_ref' => $scope->sellerRef,
            'edufy-billing-host.environment' => 'test']);
        $this->app->instance(BilliumOptions::class, BilliumOptions::fromArray(config('billium')));
        $entity = (string) Str::uuid7();
        DB::table('bil_legal_entities')->insert(['id' => $entity, 'owner_type' => 'parent', 'owner_id' => $this->world->actor,
            'entity_kind' => 'individual', 'legal_name' => 'Buyer', 'tax_regime' => 'individual_none', 'status' => 'active_individual']);
        DB::table('bil_billing_profiles')->insert(['id' => (string) Str::uuid7(), 'legal_entity_id' => $entity,
            'billium_account_ref' => 'acct:'.$this->world->actor, 'contact_email' => 'buyer@example.test']);
        Storage::fake('local');
        [$merchant, $cap] = $this->checkoutMerchant($scope);
        $selection = new FinancialScope($scope->installationRef, $scope->sellerRef, 'test', $scope->intentOwnerNamespace, $profile);
        $store = app(ExecutionStore::class);
        $runner = app(OperationRunner::class);
        $runner->run(new OperationSpec('execution.merchant_fixture', $scope->sellerRef, 'test', FinancialMode::Administrative,
            ModuleOperationClass::HistoricalRead, ['execution', 'platform'], financialScope: $selection),
            function (TransactionContext $ctx) use ($merchant, $cap, $store, $scope) {
                $store->appendMerchantRevision($ctx, $merchant, $cap);
                $registry = app(DatabaseMerchantRegistry::class);
                foreach (['new', 'lookup', 'refund'] as $purpose) {
                    $registry->appendLifecycle($ctx, $scope, 'revision', 'enable-'.$purpose, $purpose === 'new' ? 'enable_new' : 'enable_recovery',
                        $purpose, new DateTimeImmutable('-1 day'), $purpose === 'new' ? null : new DateTimeImmutable('+1 day'), 'approved', 'approval-'.$purpose);
                    $registry->appendCredential($ctx, $merchant, 'credential-'.$purpose, 'version', $merchant->credentialRef, $purpose,
                        new DateTimeImmutable('-1 day'), new DateTimeImmutable('+1 day'), 'proof-'.$purpose, null);
                }

                return new PlatformReceipt('execution.fixture', ['ready' => true]);
            })->orThrow();
        $runner->run(new OperationSpec('execution.namespace_fixture', $scope->sellerRef, 'test', FinancialMode::Active,
            ModuleOperationClass::NewIntent, ['execution', 'platform'], financialScope: $selection), function (TransactionContext $ctx) use ($scope, $store) {
                $store->transitionNamespace($ctx, $scope, NamespaceState::Open, 0, 'complete-history');

                return new PlatformReceipt('execution.fixture', ['ready' => true]);
            })->orThrow();
        $order = $group->orders[0];
        $key = 'order_group:'.$group->groupId;
        $intent = 'intent:'.$key;
        $origin = new OriginDecision($scope, $key, $intent, 'checkout', $profile, 1, null,
            'sha256:'.hash('sha256', $key), 'policy', null);
        $this->signedClaims('origin', [$scope, $key, $intent], get_object_vars($origin));
        $release = config('billium.execution.release_evidence_ref');
        $retention = config('billium.execution.retention_policy_ref');
        $this->signedClaims('release', [$scope->installationRef, 'test', $release, $retention]);
        $this->registerDocumentProfiles(new DocumentScope($scope->sellerRef, 'test'), $order->placedAt->format('Y'));
        // Supply authority proofs for the exact command and the attempt that Billium itself generates.
        $real = app(RootPaymentCommands::class);
        $root = $this->createMock(RootPaymentCommands::class);
        $root->expects(self::once())->method('admit')->willReturnCallback(function ($route, $command) use (
            $real, $scope, $key, $intent, $profile, $merchant, $cap, $origin, $release, $retention, $store
        ) {
            $binding = new FrozenBinding($scope, $profile, $intent, $key, 'revision', 'account', 'yookassa', 'yookassa.v1',
                $cap->digest, PaymentIdentity::semantic($scope, $command, $merchant, $origin), PaymentIdentity::VERSION,
                null, 'checkout', $origin, $command->source->orderRef);
            $this->signedClaims('readiness', [$release, $retention, $binding, EffectKind::Charge, 'RUB']);
            $this->signedClaims('payment', [$binding, $key], ['segment' => 'b2c', 'method' => 'card',
                'returnUrl' => 'https://checkout.example.test/return', 'cashRegister' => 'yookassa',
                'operation_key' => $key, 'legalDocumentRef' => 'legal:'.$key]);
            $admission = $real->admit($route, $command)->orThrow();
            $attempt = $store->attempt($scope, $admission->body['evidenceRefs'][0]);
            $ticket = new DispatchRequest($scope, $key, $attempt->attemptRef, $attempt->providerReference, EffectKind::Charge,
                $command->money, AuthorityClaims::bindingDigest($binding), $cap->digest, 'owner-1', 1, 1, 1, 1,
                $attempt->leaseFence + 1, 'billium.psp_dispatch.v1');
            $this->signedClaims('writer', [$ticket], ['issuerRef' => 'authority', 'egressFenceRef' => 'fence']);

            return $admission;
        });
        $this->app->instance(RootPaymentCommands::class, $root);
        $fiscal = app(FiscalOrchestrator::class);
        app(EdufyFiscalPolicySelector::class)->configure($fiscal, $scope, $profile, FiscalOperationKind::Charge, 'b2c', 'card');
        $this->app->instance(BillingPaymentPort::class, app(BilliumPaymentAdapter::class));
        $remote = [];
        $charges = 0;
        $redirect = 'https://checkout.example.test/confirm';
        Http::fake(function ($request) use (&$remote, &$charges, $redirect, $key) {
            if ($request->method() === 'POST') {
                $charges++;
                self::assertSame([$key], $request->header('Idempotence-Key'));
                self::assertSame('buyer@example.test', $request['receipt']['customer']['email']);
                self::assertSame(['5.00', '5.00'], array_column(array_column($request['receipt']['items'], 'amount'), 'value'));
                $remote = ['id' => 'yk-07', 'test' => true, 'recipient' => ['account_id' => 'shop'],
                    'metadata' => $request['metadata'], 'amount' => $request['amount'], 'status' => 'pending',
                    'confirmation' => ['confirmation_url' => $redirect, 'type' => 'redirect']];
            }
            if (str_contains($request->url(), '/receipts')) {
                return Http::response(['items' => [['id' => 'receipt-07', 'type' => 'payment', 'payment_id' => 'yk-07',
                    'status' => 'succeeded', 'fiscal_document_number' => '7']]]);
            }

            return Http::response($remote);
        });
        $payments = app(Payments::class);
        $pending = $payments->initiate(new InitiatePayment($order->id, 'billium_acquiring'));
        self::assertSame($redirect, $pending->actionUrl);
        self::assertSame($key.'/'.$order->id->value, $pending->externalId);
        $remote['status'] = 'succeeded';
        // The provider changed state before the next scheduled lookup. Make that poll due.
        self::assertSame(1, DB::connection('commerce_maintenance')->table('commerce.billium_execution_dispatch_work')
            ->where(['installation_ref' => $scope->installationRef, 'seller_ref' => $scope->sellerRef,
                'environment' => $scope->environment, 'operation_ref' => $key, 'state' => 'due'])
            ->update(['due_at' => DB::raw('clock_timestamp()')]));
        app(BilliumPaymentOutcomeToCommerzBridge::class)->reconcile($key, $payments);
        self::assertSame(1, $charges);
        $intents = $fiscal->intentsForRoot($scope, $key);
        self::assertCount(1, $intents);
        self::assertSame(FiscalIntentState::Registered, $intents[0]->state);
    }

    public function test_e2e_07_order_allocation_and_two_independent_line_effects(): void
    {
        $listing = $this->listing();
        $seller = 'tutor_'.$listing->author_profile_id;
        $group = app(Checkout::class)->placeGroup($this->cart([$this->item('edufy.listing', $seller, $listing->id), $this->item('edufy.tutor_pack', $seller)]));
        self::assertCount(1, $group->orders);
        $order = $group->orders[0];
        $this->acquire($group);
        $this->deliver('sales.payment_state_changed', 'order:'.$order->id->value, 2);
        self::assertSame(1, DB::table('mkt_payment_group_allocations')->where('order_group_id', $group->groupId)->count());
        self::assertSame(2, DB::table('mkt_order_line_fulfillments')->where('order_id', $order->id->value)->count());
        $purchase = DB::table('mkt_purchases')->where('listing_id', $listing->id)->sole();
        self::assertSame($purchase->amount, bcadd($purchase->commission_amount, $purchase->author_amount, 2));
        self::assertSame($purchase->author_amount, DB::table('mkt_author_ledger')->where('purchase_id', $purchase->id)->soleValue('delta'));
        $pool = DB::table('bil_tariffler_pool_refs')->where('business_ref', 'pool:tutor:'.$this->world->actor.':tutor_seconds')->sole();
        self::assertSame('v1', DB::table('trf_meters')->where(['id' => $pool->meter_id, 'meter_key' => 'tutor.seconds'])->soleValue('version'));
        self::assertSame('3600', DB::table('trf_grants')->where('pool_id', $pool->pool_uuid)->soleValue('granted'));
    }

    public function test_e2e_08_group_recovery_physical_dispatch_and_immutable_credit_expiry(): void
    {
        $listing = $this->listing();
        $items = [$this->item(), $this->item('edufy.listing', 'tutor_'.$listing->author_profile_id, $listing->id), $this->item('variant', 'school_'.$this->world->school)];
        $group = app(Checkout::class)->placeGroup($this->cart($items));
        self::assertCount(3, $group->orders);
        $this->loseChargeResponse = true;
        $this->assertThrows(fn () => $this->pay($group->orders[0]), PaymentOutcomeUnknown::class);
        foreach (array_slice($group->orders, 1) as $order) {
            $this->pay($order);
        }
        app(BilliumPaymentOutcomeToCommerzBridge::class)->reconcile('order_group:'.$group->groupId, app(Payments::class));
        self::assertSame(1, $this->charges);
        $allocations = DB::table('mkt_payment_group_allocations')->where('order_group_id', $group->groupId)->get();
        self::assertCount(3, $allocations);
        self::assertCount(1, $allocations->pluck('external_payment_ref')->unique());
        self::assertSame($group->total->amountMinor, $allocations->sum('allocated_minor'));
        foreach ($group->orders as $order) {
            DB::table('cmz_orders')->where('id', $order->id->value)->update(['updated_at' => now()->addDays(4)]);
            $this->deliver('sales.payment_state_changed', 'order:'.$order->id->value, 2);
        }
        $shipment = DB::table('mkt_order_line_fulfillments')->where('sellable_ref', (string) $items[2])->sole();
        self::assertSame('awaiting_shipment', $shipment->status);
        self::assertNotEmpty($shipment->shipment_dispatch_id);
        self::assertSame($shipment->downstream_ref, $shipment->shipment_dispatch_id);
        $receipt = DB::table('mkt_order_line_fulfillments')->where('sellable_ref', (string) $items[0])->sole();
        $paidAt = DB::table('cmz_order_events')->where(['order_id' => $receipt->order_id, 'type' => 'payment_state_changed'])
            ->whereRaw("data->>'to' = 'paid'")->orderBy('id')->value('created_at');
        self::assertEquals(new DateTimeImmutable($paidAt), new DateTimeImmutable($receipt->frozen_paid_at));
        self::assertEquals((new DateTimeImmutable($paidAt))->modify('+30 days'), new DateTimeImmutable(
            DB::table('trf_grants')->where('id', $receipt->downstream_ref)->soleValue('expires_at')));
        $unknown = app(Checkout::class)->place($this->cart([$this->item('example.other')]));
        $this->pay($unknown);
        $this->assertThrows(fn () => $this->deliver('sales.payment_state_changed', 'order:'.$unknown->id->value), UnsupportedSellableFulfillmentTypeException::class);
        self::assertFalse(DB::table('mkt_order_line_fulfillments')->where('order_id', $unknown->id->value)->exists());
    }

    public function test_purchased_tariff_plan_creates_one_assignment_and_one_activation(): void
    {
        $version = DB::table('trf_plan_versions as v')->join('trf_plans as p', 'p.id', '=', 'v.plan_id')
            ->where(['v.space_id' => config('tariffler.space_id'), 'v.state' => 'published', 'p.family_key' => 'b2c_parent'])
            ->orderByDesc('v.id')->value('v.id');
        self::assertNotNull($version);
        $order = $this->paid([$this->item('edufy.tariff_plan', 'platform', $version)]);
        $line = DB::table('mkt_order_line_fulfillments')->where('order_id', $order->id->value)->sole();
        self::assertSame('fulfilled', $line->status);
        self::assertTrue(DB::table('trf_assignments')->where('id', $line->downstream_ref)->exists());
        $event = DB::table('carrier_outbox')->where('name', 'commerce.subscription.changed')
            ->whereRaw("payload->>'order_ref' = ?", ['order:'.$order->id->value])->sole();
        self::assertSame('activated', json_decode($event->payload)->change_kind);
    }

    public function test_e2e_10_approved_school_quote_issues_invoice(): void
    {
        $school = $this->world->school;
        $ministry = $this->world->ministry;
        $region = (string) Str::uuid7();
        $official = (string) Str::uuid7();
        $unit = app(B2bHierarchySyncService::class)->sync(['id' => $ministry, 'name' => 'Ministry'],
            ['id' => $region, 'name' => 'Region', 'ministry_id' => $ministry],
            ['id' => $school, 'name' => 'School', 'ministry_id' => $ministry, 'region_id' => $region], [$this->world->actor], [$official]);
        $quotes = app(B2bQuotes::class);
        $request = $quotes->submitRequest(new SubmitQuoteRequest($unit->id, $this->context->customer, $this->context,
            [new QuoteRequestLineInput('line1', $this->item(), 1)], billingAddress: new Address('RU', lines: ['Procurement'])));
        $actor = ActorRef::of('service', 'commerce');
        $quote = $quotes->publish(new PublishNegotiatedQuote($quotes->stage(new StageQuote($request->id, $actor))->id, $actor));
        $flows = app(ApprovalFlows::class);
        $flow = $flows->initiate(new InitiateApprovalFlow($unit->id, $this->context->customer, 'negotiated_quote:'.$quote->id->value, $quote->lockedTotal));
        self::assertSame(ApprovalStatus::Pending, $flow->status);
        $approved = $flows->approve(new ApproveFlow($flow->id, CustomerRef::fromString(CanonicalRef::commerzUserRef($official))));
        self::assertSame(ApprovalStatus::Approved, $approved->status);
        $placed = $quotes->convertToOrder(new ConvertQuoteToOrder($quote->id, $this->context->customer, $flow->id));
        DB::setDefaultConnection($this->adminConnection);
        $this->startFinancialSession('seller:school:'.$school);
        config(['edufy-billing-host.execution.callback_namespace' => 'checkout']);
        $caller = new Caller($this->caller->sellerRef, 'test', $this->caller->installationRef,
            $this->caller->actorRef, ['standalone-billium'], ['checkout']);
        $this->useCaller($caller);
        $entity = (string) Str::uuid7();
        DB::table('bil_legal_entities')->insert(['id' => $entity, 'owner_type' => 'school', 'owner_id' => $school,
            'entity_kind' => 'nonprofit_edu', 'legal_name' => 'Test School', 'legal_address' => 'Moscow',
            'inn' => '7701234567', 'kpp' => '770101001', 'tax_regime' => 'usn_6', 'status' => 'verified',
            'verified_by' => $this->world->actor, 'verified_at' => now()]);
        DB::table('bil_billing_profiles')->insert(['id' => (string) Str::uuid7(), 'legal_entity_id' => $entity,
            'billium_account_ref' => 'acct:school:'.$school, 'contact_email' => 'school@example.test',
            'account_kind' => 'bank_settlement', 'account_number' => '40702810000000000001', 'bik' => '044525225']);
        $scope = new DocumentScope($caller->sellerRef, 'test');
        $year = (new DateTimeImmutable(DB::table('cmz_orders')
            ->where('id', substr($placed->orderRef, 6))->soleValue('placed_at')))->format('Y');
        $this->registerDocumentProfiles($scope, $year);
        $vault = $this->createMock(DocumentStorage::class);
        $vault->expects(self::once())->method('store')->willReturnCallback(static function ($upload) {
            self::assertStringStartsWith('%PDF-', $upload->bytes);

            return new StoredBlob('blob:invoice', $upload->outputDigest, $upload->contentType, strlen($upload->bytes));
        });
        $pdf = 'https://billing.example.test/invoice.pdf';
        $vault->method('issueReadGrant')->willReturn(new TemporaryBlobGrant('blob:invoice', $pdf, new DateTimeImmutable('+5 minutes')));
        $this->app->instance(DocumentStorage::class, $vault);
        $this->app->instance(BillingPaymentPort::class, app(BilliumPaymentAdapter::class));
        $this->deliver('b2b.quote_converted', 'negotiated_quote:'.$quote->id->value, 2);
        $payment = DB::table('cmz_payments')->where('order_id', substr($placed->orderRef, 6))->sole();
        self::assertSame('billium_b2b_invoice', $payment->gateway);
        self::assertSame($pdf, $payment->action_url);
        $documents = app(LegalDocumentQueries::class);
        $invoice = $documents->find($scope, $payment->external_id);
        self::assertSame(LegalDocumentStatus::Issued, $invoice->status);
        self::assertSame($quote->lockedTotal->amountMinor, $invoice->totalMinor);
        self::assertSame(LegalDocumentStatus::Issued,
            $documents->findByEconomicRef($scope, DocumentType::Act, $payment->external_id)->status);
    }

    public function test_e2e_10_renewal_checks_consent_and_publishes_subscription_changes(): void
    {
        $consent = $this->createMock(CommerceFulfillmentPort::class);
        $consent->expects(self::once())->method('checkRenewalConsent')->with((string) $this->context->customer, 'saved:card')
            ->willReturnCallback(static function () {
                self::assertSame(0, DB::transactionLevel());

                return true;
            });
        $this->app->instance(CommerceFulfillmentPort::class, $consent);
        $registry = app(SubscriptionContracts::class);
        $ref = $this->item();
        $contract = $registry->create(new CreateSubscriptionContract($this->context->channel, $this->context->currency,
            $this->context->customer, SellingPlan::recurring('monthly', 'Monthly'), [new SubscriptionLineInput('credits', $this->snapshots[(string) $ref], 1)],
            paymentMethodRef: 'saved:card', initialBilledAmount: $this->snapshots[(string) $ref]->basePrice, startedAt: new DateTimeImmutable('-2 months')));
        $schedule = app(BillingSchedule::class);
        $renewal = $schedule->forContract($contract->id)[1];
        self::assertSame(2, $renewal->cycleNumber);
        $cycle = $schedule->processCycle($renewal->id);
        self::assertSame(BillingCycleStatus::Billed, $cycle->status);
        self::assertNotEmpty($cycle->orderRef);
        $registry->cancel($contract->id);
        foreach (['subscriptions.contract_created', 'subscriptions.contract_canceled'] as $type) {
            $ref = DB::table('cmz_outbox_messages')->where('type', $type)->whereRaw("payload->>'contract_id' = ?", [$contract->id->value])->soleValue('aggregate_ref');
            $this->deliver($type, $ref, 2);
        }
        $events = DB::table('carrier_outbox')->where('name', 'commerce.subscription.changed')
            ->whereRaw("payload->>'subscription_ref' = ?", [$contract->id->value])->get();
        self::assertCount(2, $events);
        $validator = new SchemaValidator(dirname(__DIR__, 5).'/contracts');
        foreach ($events as $row) {
            $wire = ['event_id' => $row->id, 'name' => $row->name, 'producer' => 'commerce',
                'version' => (int) $row->schema_version, 'occurred_at' => (new DateTimeImmutable($row->occurred_at))->format(DATE_ATOM),
                'correlation_id' => null, 'causation_id' => null, 'aggregate_id' => null, 'revision' => null,
                'scope' => ['type' => $row->origin_scope_type, 'id' => $row->origin_scope_id, 'owner' => 'commerce', 'purpose' => 'notification.route'],
                'payload' => json_decode($row->payload, true, flags: JSON_THROW_ON_ERROR)];
            self::assertSame([], $validator->validate($wire, SchemaValidator::BASE.'commerce/events/commerce.subscription.changed/v1.schema.json'));
        }
        self::assertEqualsCanonicalizing(['activated', 'cancelled'], $events->map(fn ($row) => json_decode($row->payload)->change_kind)->all());
    }

    public function test_revoked_consent_keeps_the_renewal_order_unplaced(): void
    {
        $consent = $this->createMock(CommerceFulfillmentPort::class);
        $consent->expects(self::once())->method('checkRenewalConsent')->with((string) $this->context->customer, 'saved:expired')->willReturn(false);
        $this->app->instance(CommerceFulfillmentPort::class, $consent);
        $ref = $this->item();
        $contract = app(SubscriptionContracts::class)->create(new CreateSubscriptionContract($this->context->channel,
            $this->context->currency, $this->context->customer, SellingPlan::recurring('monthly', 'Monthly'),
            [new SubscriptionLineInput('credits', $this->snapshots[(string) $ref], 1)],
            paymentMethodRef: 'saved:expired', initialBilledAmount: $this->snapshots[(string) $ref]->basePrice, startedAt: new DateTimeImmutable('-2 months')));
        $schedule = app(BillingSchedule::class);
        $renewal = $schedule->forContract($contract->id)[1];
        self::assertSame(2, $renewal->cycleNumber);
        $result = $schedule->processCycle($renewal->id);
        self::assertContains($result->status, [BillingCycleStatus::Retrying, BillingCycleStatus::Failed]);
        self::assertNull($result->orderRef);
    }

    private function binding(string $ref): object
    {
        return DB::table('mkt_payment_refund_bindings')->where('refund_reference', $ref)->sole();
    }

    private function grant(string $lineId): object
    {
        $id = DB::table('mkt_order_line_fulfillments')->where('order_line_id', $lineId)->soleValue('downstream_ref');

        return DB::table('trf_grants')->where('id', $id)->sole();
    }

    private function assertFrozen(CheckoutRefundRequest $request): object
    {
        self::assertSame(0, DB::transactionLevel());
        $binding = $this->binding($request->refundReference);
        self::assertSame('frozen_pending_submit', $binding->state);
        self::assertSame($request->freezeToken, $binding->freeze_token);
        $grant = $this->grant($binding->order_line_id);
        self::assertSame((string) $binding->frozen_credits_minor, $grant->frozen);
        self::assertSame('0', QuotaStore::free($grant));

        return $grant;
    }

    /** Exercise the real Billing finalizer and grant ledger with observable financial command boundaries. */
    private function creditNotes(int $expected): void
    {
        DB::setDefaultConnection($this->adminConnection);
        $this->startFinancialSession('seller:school:'.$this->world->school);
        $this->financialSession = true;
        $namespace = 'checkout';
        config(['edufy-billing-host.execution.callback_namespace' => $namespace]);
        $caller = new Caller($this->caller->sellerRef, 'test', $this->caller->installationRef,
            $this->caller->actorRef, $this->caller->sourceAuthorities, [$namespace]);
        $this->useCaller($caller);
        $fiscal = $this->createMock(FiscalOrchestrator::class);
        $fiscal->expects(self::exactly($expected))->method('syncActualEffectsForRoot')->willReturn([]);
        $this->app->instance(FiscalOrchestrator::class, $fiscal);
    }

    public function test_e2e_14_a_f_two_return_ids_select_two_grants_and_replay_once(): void
    {
        $this->creditNotes(2);
        $order = $this->paid([$this->item(), $this->item()]);
        $this->processor->expects(self::exactly(2))->method('initiateRefund')->willReturnCallback(function ($request) {
            $this->assertFrozen($request);

            return new CheckoutRefundStatus('succeeded', $request->refundReference);
        });
        $refunds = app(Refunds::class);
        $amount = Money::of('5.00', 'RUB');
        $this->assertThrows(fn () => $refunds->issue(new IssueRefund($order->id, $amount)), PaymentDeclined::class);
        self::assertSame('failed', DB::table('cmz_refunds')->where('order_id', $order->id->value)->soleValue('status'));
        $grantIds = [];
        foreach ($order->lines as $line) {
            $grantIds[] = $this->grant($line->id->value)->id;
            $return = new ReturnId((string) Str::uuid7());
            DB::table('cmz_returns')->insert(['id' => $return->value, 'order_id' => $order->id->value, 'created_at' => now(), 'updated_at' => now()]);
            DB::table('cmz_return_lines')->insert(['return_id' => $return->value, 'order_line_id' => $line->id->value, 'quantity' => 1]);
            $result = $refunds->issue(new IssueRefund($order->id, $amount, return: $return));
            self::assertSame(RefundStatus::Succeeded, $result->status);
            $binding = $this->binding($result->reference);
            self::assertSame($line->id->value, $binding->order_line_id);
            self::assertSame($return->value, $binding->return_id);
            self::assertSame('submitted', $binding->state);
            $this->deliver('sales.refund_succeeded', 'order:'.$order->id->value, 2);
            self::assertSame('settled', $this->binding($result->reference)->state);
            self::assertNotNull($this->grant($line->id->value)->voided_at);
        }
        self::assertCount(2, array_unique($grantIds));
    }

    public static function partialAmounts(): array
    {
        return ['all unused' => [400, 0], 'strict partial' => [200, 200]];
    }

    #[DataProvider('partialAmounts')]
    public function test_e2e_14_b_consumption_ceiling_and_exact_replacement(int $refundMinor, int $remaining): void
    {
        $this->creditNotes(1);
        $order = $this->paid([$this->item()]);
        $grant = $this->grant($order->lines[0]->id->value);
        DB::transaction(function () use ($grant) {
            DB::table('trf_pool_balances')->where('pool_id', $grant->pool_id)->update(['used' => 100]);
            DB::table('trf_grants')->where('id', $grant->id)->update(['used' => 100]);
        });
        $refunds = app(Refunds::class);
        $this->assertThrows(fn () => $refunds->issue(new IssueRefund($order->id, Money::of('5.00', 'RUB'))), PaymentDeclined::class);
        self::assertSame('failed', DB::table('cmz_refunds')->where('order_id', $order->id->value)->soleValue('status'));
        $this->processor->expects(self::once())->method('initiateRefund')->willReturnCallback(function ($request) {
            self::assertSame('400', $this->assertFrozen($request)->frozen);

            return new CheckoutRefundStatus('succeeded', $request->refundReference);
        });
        $result = $refunds->issue(new IssueRefund($order->id, Money::ofMinor($refundMinor, $this->context->currency)));
        $this->deliver('sales.refund_succeeded', 'order:'.$order->id->value, 2);
        self::assertSame('settled', $this->binding($result->reference)->state);
        $key = array_key_first($this->captured);
        self::assertSame($refundMinor, BilliumMoney::fromWire(app(LedgerQueries::class)->invoice('invoice:'.$key)['credited'])->minor);
        self::assertNotNull($this->grant($order->lines[0]->id->value)->voided_at);
        $replacement = DB::table('trf_grants')->where('replaced_grant_id', $grant->id)->get();
        self::assertCount($remaining === 0 ? 0 : 1, $replacement);
        self::assertSame($remaining, (int) $replacement->sum('initial_minor'));
        self::assertSame((string) $remaining, app(GrantLedger::class)->remaining(config('tariffler.space_id'), $grant->pool_id, new DateTimeImmutable)['available']);
    }

    public function test_e2e_14_c_open_hold_declines_with_zero_provider_calls(): void
    {
        $order = $this->paid([$this->item()]);
        $grant = $this->grant($order->lines[0]->id->value);
        DB::transaction(function () use ($grant) {
            $space = $grant->space_id;
            $snapshot = (string) Str::uuid7();
            $hold = (string) Str::uuid7();
            DB::table('trf_decision_snapshots')->insert(['space_id' => $space, 'id' => $snapshot, 'format_version' => 1,
                'effective_at' => now(), 'known_seq' => 1, 'original_basis_ref' => $grant->beneficiary_ref,
                'period_ref' => 'monthly', 'body' => '{}', 'digest' => hash('sha256', '{}')]);
            DB::table('trf_reservations')->insert(['space_id' => $space, 'id' => $hold,
                'source_ref' => (new Ref('edufy', 'service', 'ai'))->key(), 'operation_key' => $hold, 'work_ref' => $hold,
                'snapshot_id' => $snapshot, 'state' => 'held', 'lease_until' => now()->addMinute(), 'fence' => 1, 'state_version' => 1]);
            DB::table('trf_reservation_parts')->insert(['id' => (string) Str::uuid7(), 'space_id' => $space,
                'reservation_id' => $hold, 'ordinal' => 1, 'meter_id' => DB::table('trf_pools')->where('id', $grant->pool_id)->soleValue('meter_id'),
                'pool_id' => $grant->pool_id, 'grant_id' => $grant->id, 'included_max' => '100', 'billable_max' => '0']);
            DB::table('trf_grants')->where('id', $grant->id)->update(['held' => 100]);
            DB::table('trf_pool_balances')->where('pool_id', $grant->pool_id)->update(['held' => 100]);
        });
        $this->processor->expects(self::never())->method('initiateRefund');
        $this->assertThrows(fn () => app(Refunds::class)->issue(new IssueRefund($order->id, Money::of('1.00', 'RUB'))), PaymentDeclined::class);
        self::assertSame('failed', DB::table('cmz_refunds')->where('order_id', $order->id->value)->soleValue('status'));
        self::assertSame('0', $this->grant($order->lines[0]->id->value)->frozen);
    }

    public static function recovery(): array
    {
        return ['absent before send' => [null, false], 'absent after pending' => [null, true],
            'failed after timeout' => ['failed', false], 'succeeded after timeout' => ['succeeded', false]];
    }

    #[DataProvider('recovery')]
    public function test_e2e_14_d_e_f_freeze_visible_to_another_session_until_conclusive_lookup(?string $outcome, bool $submitted): void
    {
        $this->creditNotes($outcome === 'succeeded' ? 1 : 0);
        $order = $this->paid([$this->item()]);
        $source = $this->grant($order->lines[0]->id->value);
        DB::transaction(function () use ($source) {
            DB::table('trf_grants')->where('id', $source->id)->update(['used' => 100]);
            DB::table('trf_pool_balances')->where('pool_id', $source->pool_id)->update(['used' => 100]);
        });
        $recipient = new Ref('edufy', 'parent', (string) Str::uuid7());
        $recipientPool = $this->world->grant($recipient, 'ai.credits', '1');
        $this->processor->expects(self::once())->method('initiateRefund')->willReturnCallback(function ($r) use ($submitted, $recipient, $recipientPool) {
            $grant = $this->assertFrozen($r);
            self::assertSame('400', $grant->frozen);
            $previous = config('tariffler.connection');
            config(['database.connections.competing_spend' => DB::connection()->getConfig(), 'tariffler.connection' => 'competing_spend']);
            try {
                self::assertNotSame(DB::scalar('SELECT pg_backend_pid()'), DB::connection('competing_spend')->scalar('SELECT pg_backend_pid()'));
                $args = [$recipientPool, $recipient, '1', new DateTimeImmutable, [$grant->id]];
                $proof = $this->world->proof(GrantLedger::TRANSFER_GRANT, $grant->pool_id, 0, GrantLedger::transferInput(...$args));
                $receipt = app(GrantLedger::class)->transferGrant($proof, ...$args);
                self::assertContains($receipt->resultBody['reason'], ['source_grant_unavailable', 'insufficient_grants']);
            } finally {
                config(['tariffler.connection' => $previous]);
                DB::purge('competing_spend');
            }
            if (! $submitted) {
                throw new \RuntimeException('Interrupted before acknowledgement');
            }

            return new CheckoutRefundStatus('pending', $r->refundReference);
        });
        $refunds = app(Refunds::class);
        try {
            $id = $refunds->issue(new IssueRefund($order->id, Money::of('4.00', 'RUB')))->id;
            self::assertTrue($submitted);
        } catch (RefundOutcomeUnknown $error) {
            self::assertFalse($submitted);
            $id = new RefundId($error->refund);
        }
        $ref = 'refund:'.$id->value;
        self::assertSame($submitted ? 'submitted' : 'frozen_pending_submit', $this->binding($ref)->state);
        $this->processor->expects(self::once())->method('findRefundByReference')->with($ref)
            ->willReturn($outcome === null ? null : new CheckoutRefundStatus($outcome, $ref));
        if ($submitted) {
            // The provider initially acknowledged submission. Even if Commerz has recorded pending,
            // a conclusive missing provider refund must release the freeze before returning to the caller.
            self::assertNull(app(BilliumPaymentGateway::class)->findRefund($ref));
            self::assertSame('failed_released', $this->binding($ref)->state);
            self::assertSame('0', $this->grant($order->lines[0]->id->value)->frozen);

            return;
        }
        $result = $refunds->reconcile(new ReconcileRefund($id));
        if ($outcome === 'succeeded') {
            self::assertSame(RefundStatus::Succeeded, $result->status);
            $this->deliver('sales.refund_succeeded', 'order:'.$order->id->value, 2);
            self::assertSame('settled', $this->binding($ref)->state);
        } else {
            self::assertSame(RefundStatus::Failed, $result->status);
            self::assertSame('failed_released', $this->binding($ref)->state);
        }
        self::assertSame('0', $this->grant($order->lines[0]->id->value)->frozen);
    }
}
