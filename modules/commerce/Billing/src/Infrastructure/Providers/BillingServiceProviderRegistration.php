<?php

namespace Billing\Infrastructure\Providers;

use Billing\Application\Alerts\BurnRateAlerts;
use Billing\Application\Alerts\LowBalanceAlerts;
use Billing\Application\Cutover\QualifyBilliumMoneyCutover;
use Billing\Application\Entitlements\AssignEntitlement;
use Billing\Application\Entitlements\ResolveEntitlement;
use Billing\Application\Gate\ComputeAvailableCredits;
use Billing\Application\Gate\EscalateExpiredReservations;
use Billing\Application\Gate\ReleaseReservation;
use Billing\Application\Gate\ReserveCredits;
use Billing\Application\Grants\ApplyPlanChangeGrant;
use Billing\Application\Grants\ComputeGrantRemainder;
use Billing\Application\Grants\ResetGrants;
use Billing\Application\Invoices\CancelInvoice;
use Billing\Application\Invoices\InvoiceTransitionWriter;
use Billing\Application\Invoices\IssueInvoice;
use Billing\Application\Invoices\MarkInvoicePaid;
use Billing\Application\Invoices\ResolvePostpaidInvoicing;
use Billing\Application\Invoices\SweepOverdueInvoices;
use Billing\Application\Ledger\AppendEntry;
use Billing\Application\Ledger\CreditLedgerService;
use Billing\Application\Ledger\WriteCheckpoints;
use Billing\Application\Payments\ConfirmPayment;
use Billing\Application\Payments\PaymentTransitionWriter;
use Billing\Application\Payments\RefundPayment;
use Billing\Application\Payments\RegisterPayment;
use Billing\Application\Ports\AdmissionMetrics;
use Billing\Application\Ports\EntitlementGrants;
use Billing\Application\Ports\Platform\DataLifecycleRegistry;
use Billing\Application\Ports\Platform\SettingsPort;
use Billing\Application\Profiles\ReadBillingProfile;
use Billing\Application\Profiles\TransitionLegalEntityStatus;
use Billing\Application\Profiles\UpsertBillingProfile;
use Billing\Application\Reconciliation\ChainBreakIncident;
use Billing\Application\Reconciliation\ReconcileChain;
use Billing\Application\Reservations\SettlePackageUsage;
use Billing\Application\Topup\AutoTopupGuard;
use Billing\Application\Topup\RunAutoTopup;
use Billing\Application\Webhooks\ProcessWebhookEvent;
use Billing\Application\Webhooks\ReceiveProviderWebhook;
use Billing\Application\Webhooks\WebhookProcessingObserver;
use Billing\Contracts\CommerceFulfillmentPort;
use Billing\Contracts\CreditAccountAuthorityPort;
use Billing\Contracts\CreditAccountResolver;
use Billing\Contracts\CreditGate;
use Billing\Contracts\CreditLedger;
use Billing\Contracts\CreditLedgerQuery;
use Billing\Contracts\Cutover\BilliumCutoverQualificationPort;
use Billing\Contracts\EntitlementPort;
use Billing\Contracts\PackageUsageSettlementPort;
use Billing\Contracts\PaymentProviderPort;
use Billing\Contracts\PaymentRegistrarPort;
use Billing\Contracts\Payments\BillingPaymentPort;
use Billing\Contracts\Payments\CheckoutPaymentRequest;
use Billing\Contracts\Payments\CheckoutPaymentStatus;
use Billing\Contracts\Payments\CheckoutRefundRequest;
use Billing\Contracts\Payments\CheckoutRefundStatus;
use Billing\Contracts\RefundAuthorizationPort;
use Billing\Contracts\SchoolPortalEntitlementPort;
use Billing\Contracts\Segments\ActorSegmentResolver;
use Billing\Contracts\Segments\VerifiedAuthorPort;
use Billing\Contracts\TariffCatalogPort;
use Billing\Contracts\WebhookProcessingObserverPort;
use Billing\Domain\Fsm\InvoiceMachine;
use Billing\Domain\Fsm\PaymentMachine;
use Billing\Domain\Models\BalanceCheckpoint;
use Billing\Domain\Models\Entitlement;
use Billing\Domain\Models\Invoice;
use Billing\Domain\Models\Payment;
use Billing\Domain\Models\PaymentWebhook;
use Billing\Infrastructure\Billium\Cutover\CreditUnitCapabilityCheck;
use Billing\Infrastructure\Billium\Documents\EdufyDocumentRenderer;
use Billing\Infrastructure\Billium\Documents\EdufyEdoDocumentDelivery;
use Billing\Infrastructure\Billium\Fiscal\AtolFiscalDriver;
use Billing\Infrastructure\Billium\Payments\BankTransferPaymentDriver;
use Billing\Infrastructure\Billium\Payments\EdufyDispatchEgress;
use Billing\Infrastructure\Billium\Payments\EdufyExecutionReadiness;
use Billing\Infrastructure\Billium\Payments\EdufyMerchantCredentials;
use Billing\Infrastructure\Billium\Payments\YooKassaPaymentDriver;
use Billing\Infrastructure\Billium\Relay\DeliveryStore;
use Billing\Infrastructure\Billium\Relay\PeriodBilling;
use Billing\Infrastructure\Billium\Relay\SourceWindowCloseConsumer;
use Billing\Infrastructure\Billium\Runtime\CheckoutFinancialCaller;
use Billing\Infrastructure\Billium\Runtime\EdufyBilliumEventPublisher;
use Billing\Infrastructure\Billium\Runtime\FinancialSessionAuthorityClient;
use Billing\Infrastructure\BilliumRust\AcquisitionSagaReconciler;
use Billing\Infrastructure\BilliumRust\BilliumProjectionConsumer;
use Billing\Infrastructure\BilliumRust\BilliumRustPaymentFacade;
use Billing\Infrastructure\BilliumRust\EdufyBilliumRustConfig;
use Billing\Infrastructure\BilliumRust\PullHostSpiWorker;
use Billing\Infrastructure\BilliumRust\RustOverageUsageRelay;
use Billing\Infrastructure\BilliumRust\RustPaymentReconcileAdapter;
use Billing\Infrastructure\Clients\Files\HttpDocumentVaultClient;
use Billing\Infrastructure\Contracts\BillingCommerceFulfillmentAdapter;
use Billing\Infrastructure\Contracts\BillingRefundAuthorizationAdapter;
use Billing\Infrastructure\Contracts\BilliumPaymentAdapter;
use Billing\Infrastructure\Entitlements\EntitlementRepository;
use Billing\Infrastructure\Erasure\BillingRetainHandler;
use Billing\Infrastructure\Gate\CreditAccountResolverImpl;
use Billing\Infrastructure\Gate\CreditGateService;
use Billing\Infrastructure\Gate\GateMetrics;
use Billing\Infrastructure\Gate\OverdueInvoiceChecker;
use Billing\Infrastructure\Ledger\LedgerQueryRepository;
use Billing\Infrastructure\Ledger\LedgerTailLocator;
use Billing\Infrastructure\Ledger\LedgerTailQuery;
use Billing\Infrastructure\Lifecycle\BillingLifecycleHandlers;
use Billing\Infrastructure\Lifecycle\LocalDataLifecycleRegistry;
use Billing\Infrastructure\Messaging\BijectionRepairConsumer;
use Billing\Infrastructure\Metrics\BillingMetrics;
use Billing\Infrastructure\Payments\FakePaymentProvider;
use Billing\Infrastructure\Payments\InvoiceNumberGenerator;
use Billing\Infrastructure\Payments\ManualPaymentProvider;
use Billing\Infrastructure\Payments\NullPaymentProvider;
use Billing\Infrastructure\Payments\PaymentProviderManager;
use Billing\Infrastructure\Segments\EdufyActorSegmentResolver;
use Billing\Infrastructure\Segments\UnavailableVerifiedAuthorPort;
use Billing\Infrastructure\Settings\PolicySnapshotSettings;
use Billing\Infrastructure\Tariffler\AuthorityRevocationConsumer;
use Billing\Infrastructure\Tariffler\EdufyAuthorityVerifier;
use Billing\Infrastructure\Tariffler\EdufyCoverageEvidence;
use Billing\Infrastructure\Tariffler\EdufyQualifiedBillingRoute;
use Billing\Infrastructure\Tariffler\Evaluators\EdufyAiCreditsPolicyEvaluator;
use Billing\Infrastructure\Tariffler\Evaluators\EdufyMessengerPolicyEvaluator;
use Billing\Infrastructure\Tariffler\Evaluators\EdufySocialPolicyEvaluator;
use Billing\Infrastructure\Tariffler\PreparedReserveCommand;
use Billing\Infrastructure\Tariffler\PreparedTarifflerReservePort;
use Billing\Infrastructure\Tariffler\TariffCatalog;
use Billing\Infrastructure\Tariffler\TarifflerBilliumUsageSettlement;
use Billing\Infrastructure\Tariffler\TarifflerPoolRefRepository;
use Billing\Infrastructure\Tariffler\TarifflerSchoolPortalEntitlement;
use Billing\Infrastructure\Tariffler\TutorSecondsMeterDefinition;
use Billing\Infrastructure\Tenancy\BillingBilliumCarrierRule;
use Billing\Infrastructure\Tenancy\BillingTenantSqlExemption;
use Billing\Presentation\Console\AssignEntitlementCommand;
use Billing\Presentation\Console\BackfillLedgerSeqCommand;
use Billing\Presentation\Console\BilliumCutoverFenceCommand;
use Billing\Presentation\Console\BilliumInstallationPassportCommand;
use Billing\Presentation\Console\BilliumSpiWorkerCommand;
use Billing\Presentation\Console\EscalateReservationsCommand;
use Billing\Presentation\Console\MigrateLegacyCreditAccountsCommand;
use Billing\Presentation\Console\ProcessWebhooksCommand;
use Billing\Presentation\Console\ReconcileChainCommand;
use Billing\Presentation\Console\RelayBillableUsageCommand;
use Billing\Presentation\Console\ResetGrantsCommand;
use Billing\Presentation\Console\RunBillingDetectorsCommand;
use Billing\Presentation\Console\SealQuotaWindowCommand;
use Billing\Presentation\Console\SweepOverdueCommand;
use Billing\Presentation\Console\WriteBalanceCheckpointsCommand;
use Billing\Presentation\Internal\BatchEntitlementHandlers;
use Billing\Presentation\Internal\BillingProfileHandlers;
use Billing\Presentation\Internal\CreditPolicyHandlers;
use Billing\Presentation\Internal\DocumentListHandlers;
use Billing\Presentation\Internal\EntitlementHandlers;
use Billing\Presentation\Internal\OverageConsentHandlers;
use Billing\Presentation\Internal\PaymentReconcileHandlers;
use Billing\Presentation\Internal\QuotaDelegationHandlers;
use Billing\Presentation\Internal\ReservationHandlers;
use Billing\Presentation\Internal\SchoolCreditReadHandlers;
use Billing\Presentation\Internal\TariffManageHandlers;
use Billium\Collection\Contracts\CollectionConsentGuard;
use Billium\Contracts\Contracts\Codec;
use Billium\Core\Configuration\BilliumOptions;
use Billium\Core\Contracts\Runtime\AuthenticatedObservationContext;
use Billium\Core\Contracts\Runtime\CallerContext;
use Billium\Core\Contracts\Runtime\EventPublisher;
use Billium\Core\Contracts\Runtime\FinancialAuthorityEvidence;
use Billium\Core\Contracts\Runtime\FinancialSessionAdmission;
use Billium\Core\Contracts\Runtime\QualifiedFactualCommandPublisher;
use Billium\Core\Data\Runtime\Caller;
use Billium\Core\Data\Runtime\FactualCommandBinding;
use Billium\Core\Data\Runtime\FinancialScope;
use Billium\Core\Database\RlsSessionContext;
use Billium\Core\Internal\Runtime\TransportObservationContext;
use Billium\Documents\Contracts\DocumentRenderer;
use Billium\Documents\Contracts\DocumentStorage;
use Billium\Documents\Contracts\DocumentTaxSnapshotPort;
use Billium\Documents\Contracts\LegalDocumentQueries;
use Billium\Execution\Contracts\AdapterQualification;
use Billium\Execution\Contracts\DispatchEgress;
use Billium\Execution\Contracts\ExecutionOriginResolver;
use Billium\Execution\Contracts\ExecutionReadiness;
use Billium\Execution\Contracts\ExecutionStore;
use Billium\Execution\Contracts\Fiscal\FiscalDriver;
use Billium\Execution\Contracts\Fiscal\FiscalDrivers;
use Billium\Execution\Contracts\MerchantCredentials;
use Billium\Execution\Contracts\MerchantRegistry;
use Billium\Execution\Contracts\PaymentDriver;
use Billium\Execution\Contracts\PaymentDrivers;
use Billium\Execution\Contracts\ProviderAbsenceVerifier;
use Billium\Execution\Contracts\WriterAdmission;
use Billium\Execution\Data\CapabilitySnapshot;
use Billium\Execution\Data\DriverRequest;
use Billium\Execution\Data\ExecutionScope;
use Billium\Execution\Data\InventoryPage;
use Billium\Execution\Data\LookupRequest;
use Billium\Execution\Data\MaterialSnapshot;
use Billium\Execution\Data\MerchantRevision;
use Billium\Execution\Data\ProviderEvidence;
use Billium\Execution\Data\ProviderLookupResult;
use Billium\Execution\Data\ResolvedCredentials;
use Billium\Laravel\CollectionClient;
use Billium\Laravel\CommercialClient;
use Billium\Laravel\DocumentsClient;
use Billium\Laravel\EventFeedClient;
use Billium\Laravel\ExecutionTaskClient;
use Billium\Laravel\ReceiptRecoveryClient;
use Billium\Laravel\ReceivablesClient;
use Billium\Laravel\UsageClient;
use Billium\Laravel\Wire\SignedTransport;
use Billium\Ledger\Contracts\QualifiedObservationApplier;
use Billium\Ledger\Internal\Observation\ParkedDrainer;
use Billium\Platform\Data\EventContracts\PublicEventDestinations;
use Billium\Platform\Data\Migration\RoutingScope;
use Billium\Platform\Internal\CommandOutbox\CommandOutboxRelay;
use Billium\Platform\Internal\Outbox\OutboxRelay;
use Billium\Rating\Contracts\TaxSnapshotPort;
use Billium\Usage\Contracts\SourceCompletenessIntake;
use Billium\Usage\Contracts\UsageAttribution;
use Edufy\Kernel\Lifecycle\LifecycleRegistrar;
use Edufy\Kernel\StateMachine\StateMachineRegistrar;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantSqlCarrierPolicies;
use Edufy\Kernel\Tenancy\TenantSqlOwnerExemptions;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Runtime\Database\ConnectionHygiene;
use Edufy\Wire\Client\OwnerEndpoint;
use Edufy\Wire\Client\WireClient;
use Edufy\Wire\Contracts\ContractCatalog;
use Edufy\Wire\ErrorCode;
use Edufy\Wire\Server\AtomicIdempotencyRegistry;
use Edufy\Wire\Server\CredentialStore;
use Edufy\Wire\Server\HandlerRegistry;
use Edufy\Wire\Server\IdempotencyRegistry;
use Edufy\Wire\Server\PostgresIdempotencyRegistry;
use Edufy\Wire\Server\RetryableAtomicIdempotencyRegistry;
use Edufy\Wire\Server\WireKernel;
use Edufy\Wire\WireConfigurationError;
use Edufy\Wire\WireException;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\PostgresConnection;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\ServiceProvider;
use LogicException;
use Packman\Plugins\Contracts\Registry\ExtensionPlugin;
use Packman\Plugins\Data\Plugin\PluginManifest;
use Packman\Plugins\Laravel\ExtensionRegistrar;
use Packman\Plugins\Laravel\PluginRegistrar;
use Tariffler\Core\Contracts\AuthorityVerifier;
use Tariffler\Core\Contracts\FeatureEvaluator;
use Tariffler\Core\Data\AccessQuery;
use Tariffler\Core\Data\AuthorityEvidence;
use Tariffler\Core\Data\AuthorityProof;
use Tariffler\Core\Data\CommandIdentity;
use Tariffler\Core\Data\Ref;
use Tariffler\Core\Enums\EvidenceOutcome;
use Tariffler\Quotas\Contracts\BillingRouteSupport;
use Tariffler\Quotas\Contracts\DeliveryEvidence;
use Tariffler\Quotas\Contracts\MeterDefinition;
use Tariffler\Quotas\Data\ReservationReceipt;
use Tariffler\Quotas\Usage\ReserveUsage;
use Tenant\Contracts\Runtime\TenantRuntime;
use Tenant\Data\Context\Purpose;

// Contracts is the only public module surface. Neighbor modules depend on Contracts,
// not this module's Application. Operations are verb+object without an Action suffix; Services stay internal.
abstract class BillingServiceProviderRegistration extends ServiceProvider
{
    public function register(): void
    {
        $this->app->scopedIf(VerifiedAuthorPort::class, UnavailableVerifiedAuthorPort::class);
        $this->app->scoped(ActorSegmentResolver::class, EdufyActorSegmentResolver::class);
        $this->app->when(EdufyActorSegmentResolver::class)->needs(\Closure::class)->give(
            fn () => $this->segmentOwnerClient(...),
        );
        $this->registerBilliumRust();
        $this->app->scoped(BillingPaymentPort::class, static function ($app): BillingPaymentPort {
            $engine = $app->make(EdufyBilliumRustConfig::class)->engine;

            return match ($engine) {
                EdufyBilliumRustConfig::ENGINE_PHP => $app->make(BilliumPaymentAdapter::class),
                EdufyBilliumRustConfig::ENGINE_RUST => $app->make(BilliumRustPaymentFacade::class),
                EdufyBilliumRustConfig::ENGINE_RUST_SHADOW => new readonly class($app->make(BilliumPaymentAdapter::class), new BilliumRustPaymentFacade($app->make(ReceivablesClient::class), $app->make(ExecutionTaskClient::class), $app->make(ReceiptRecoveryClient::class), $app->make(EdufyBilliumRustConfig::class)->asShadowOnly(), $app->bound(TenantRuntime::class) ? $app->make(TenantRuntime::class) : null, $app->make(EventFeedClient::class), merchants: $app->bound(MerchantRegistry::class) ? $app->make(MerchantRegistry::class) : null, financialCaller: $app->bound(CheckoutFinancialCaller::class) ? $app->make(CheckoutFinancialCaller::class) : null)) implements BillingPaymentPort
                {
                    public function __construct(
                        private BilliumPaymentAdapter $primary,
                        private BilliumRustPaymentFacade $shadow,
                    ) {}

                    public function initiateAcquiringPayment(CheckoutPaymentRequest $request): CheckoutPaymentStatus
                    {
                        $result = $this->primary->initiateAcquiringPayment($request);
                        try {
                            $this->shadow->initiateAcquiringPayment($request);
                        } catch (\Throwable) {
                            // Shadow execution must never fail primary checkout before Phase 05 cutover.
                        }

                        return $result;
                    }

                    public function findPaymentByReference(string $reference): ?CheckoutPaymentStatus
                    {
                        return $this->primary->findPaymentByReference($reference);
                    }

                    public function initiateRefund(CheckoutRefundRequest $request): CheckoutRefundStatus
                    {
                        return $this->primary->initiateRefund($request);
                    }

                    public function findRefundByReference(string $reference): ?CheckoutRefundStatus
                    {
                        return $this->primary->findRefundByReference($reference);
                    }

                    public function issueB2bInvoice(CheckoutPaymentRequest $request): CheckoutPaymentStatus
                    {
                        $result = $this->primary->issueB2bInvoice($request);
                        try {
                            $this->shadow->issueB2bInvoice($request);
                        } catch (\Throwable) {
                            // Shadow execution must never fail primary checkout before Phase 05 cutover.
                        }

                        return $result;
                    }
                },
                default => throw new LogicException("Unsupported BILLING_ENGINE '{$engine}'."),
            };
        });
        $this->app->scoped(CommerceFulfillmentPort::class, BillingCommerceFulfillmentAdapter::class);
        $this->app->scoped(RefundAuthorizationPort::class, BillingRefundAuthorizationAdapter::class);
        $this->registerBillium();
        $this->registerTariffler();
        $this->app->bind(DeliveryEvidence::class, DeliveryStore::class);
        $this->app->scoped(SourceWindowCloseConsumer::class);
        $this->registerUnavailableAdapters();
        $this->registerWire();
        $modulePath = dirname(__DIR__, 3);
        $this->mergeConfigFrom(path: $modulePath.'/config/billing.php', key: 'billing');
        $this->mergeConfigFrom(path: $modulePath.'/config/vaulter.php', key: 'files.vaulter');

        $this->app->scoped(CreditLedger::class, CreditLedgerService::class);
        $this->app->scoped(CreditLedgerQuery::class, LedgerQueryRepository::class);
        $this->app->scoped(LedgerTailLocator::class, LedgerTailQuery::class);
        $this->app->scoped(AppendEntry::class, AppendEntry::class);
        $this->app->scoped(WriteCheckpoints::class, WriteCheckpoints::class);
        $this->app->scoped(ComputeAvailableCredits::class, ComputeAvailableCredits::class);
        $this->app->scoped(ReserveCredits::class, ReserveCredits::class);
        $this->app->scoped(ReleaseReservation::class, ReleaseReservation::class);
        $this->app->scoped(EscalateExpiredReservations::class, EscalateExpiredReservations::class);
        $this->app->scoped(CreditAccountResolver::class, CreditAccountResolverImpl::class);
        $this->app->scoped(OverdueInvoiceChecker::class, OverdueInvoiceChecker::class);
        $this->app->scoped(GateMetrics::class, GateMetrics::class);
        $this->app->scoped(AdmissionMetrics::class, GateMetrics::class);
        $this->app->scoped(BillingMetrics::class, BillingMetrics::class);
        // Prepared consumer only. Event subscription/transport cutover belongs to U5 after U6 review.
        $this->app->scoped(BijectionRepairConsumer::class, BijectionRepairConsumer::class);
        $this->app->scoped(ChainBreakIncident::class, ChainBreakIncident::class);
        $this->app->scoped(ReconcileChain::class, ReconcileChain::class);
        $this->app->scoped(LowBalanceAlerts::class, LowBalanceAlerts::class);
        $this->app->scoped(BurnRateAlerts::class, BurnRateAlerts::class);
        $this->app->scoped(CreditGate::class, CreditGateService::class);
        $this->app->scoped(EntitlementRepository::class, EntitlementRepository::class);
        $this->app->scoped(EntitlementGrants::class, fn ($app) => $app->make(EntitlementRepository::class));
        $this->app->scoped(EntitlementPort::class, ResolveEntitlement::class);
        $this->app->scoped(SchoolPortalEntitlementPort::class, TarifflerSchoolPortalEntitlement::class);
        $this->app->scoped(ResolveEntitlement::class, ResolveEntitlement::class);
        $this->app->scoped(AssignEntitlement::class, AssignEntitlement::class);
        $this->app->scoped(ComputeGrantRemainder::class, ComputeGrantRemainder::class);
        $this->app->scoped(ResetGrants::class, ResetGrants::class);
        $this->app->scoped(ApplyPlanChangeGrant::class, ApplyPlanChangeGrant::class);
        $this->app->scoped(InvoiceTransitionWriter::class, InvoiceTransitionWriter::class);
        $this->app->scoped(ResolvePostpaidInvoicing::class, ResolvePostpaidInvoicing::class);
        $this->app->scoped(PaymentTransitionWriter::class, PaymentTransitionWriter::class);
        $this->app->scoped(IssueInvoice::class, IssueInvoice::class);
        $this->app->scoped(CancelInvoice::class, CancelInvoice::class);
        $this->app->scoped(MarkInvoicePaid::class, MarkInvoicePaid::class);
        $this->app->scoped(SweepOverdueInvoices::class, SweepOverdueInvoices::class);
        $this->app->scoped(RegisterPayment::class, RegisterPayment::class);
        $this->app->alias(RegisterPayment::class, PaymentRegistrarPort::class);
        $this->app->scoped(ConfirmPayment::class, ConfirmPayment::class);
        $this->app->scoped(RefundPayment::class, RefundPayment::class);
        $this->app->scoped(ReceiveProviderWebhook::class, ReceiveProviderWebhook::class);
        $this->app->scoped(WebhookProcessingObserver::class, WebhookProcessingObserver::class);
        $this->app->alias(WebhookProcessingObserver::class, WebhookProcessingObserverPort::class);
        $this->app->scoped(ProcessWebhookEvent::class, ProcessWebhookEvent::class);
        $this->app->scoped(AutoTopupGuard::class, AutoTopupGuard::class);
        $this->app->scoped(RunAutoTopup::class, RunAutoTopup::class);
        $this->app->scoped(NullPaymentProvider::class, NullPaymentProvider::class);
        $this->app->scoped(ManualPaymentProvider::class, ManualPaymentProvider::class);
        $this->app->scoped(FakePaymentProvider::class, static function () {
            FakeProviderGuard::assertAllowed();

            return new FakePaymentProvider;
        });
        $this->app->scoped(PaymentProviderManager::class, PaymentProviderManager::class);
        $this->app->scoped(PaymentProviderPort::class, PaymentProviderManager::class);
        $this->app->scoped(InvoiceNumberGenerator::class, InvoiceNumberGenerator::class);
    }

    public function boot(): void
    {
        if (config('billing.payment.driver') === 'fake') {
            FakeProviderGuard::assertAllowed();
        }
        $this->registerBilliumDocumentPorts();
        if ($this->app->runningInConsole() && config('billium_rust.engine') === EdufyBilliumRustConfig::ENGINE_RUST) {
            Artisan::command('billing:project-billium {seller}', function (string $seller): int {
                return app(TenantRuntime::class)->run(EdufyExecutionReadiness::sellerSelection($seller), new Purpose('billing:projections'),
                    static function () use ($seller): int {
                        app(BilliumProjectionConsumer::class)->consume($seller);

                        return 0;
                    });
            })->purpose('Apply one seller page to the Commerce projections and carrier outbox');
        }
        if ($this->app->runningInConsole() && config('edufy-billing-host.bindings.payment_drivers.bank_transfer')) {
            Artisan::command('commerce.payments.reconcile {seller} {namespace} {operation}',
                function (string $seller, string $namespace, string $operation): int {
                    $selection = EdufyExecutionReadiness::sellerSelection($seller);

                    return app(TenantRuntime::class)->run($selection, new Purpose('billing:reconcile'),
                        function () use ($seller, $namespace, $operation): int {
                            $scope = new ExecutionScope(config('billium.installation_ref'), $seller,
                                config('edufy-billing-host.environment'), $namespace);

                            return app(BankTransferPaymentDriver::class)->reconcile($scope, $operation) ? 0 : 1;
                        });
                })->purpose('Reconcile an issued bank-transfer invoice against its authenticated bank statement');
        }

        // Review A F1 / owner decision R1: this owner's tenant SQL rules, read by the generic runtime guard.
        if (config('edufy-billing-host.rls.scope_groups')) {
            $this->app->make(TenantSqlCarrierPolicies::class)->rule(new BillingBilliumCarrierRule);
        }
        $this->app->make(TenantSqlOwnerExemptions::class)->register(new BillingTenantSqlExemption);
        if (! $this->app->bound(CreditGate::class)) {
            throw new LogicException('Billing CreditGate binding is required for AI runs.');
        }

        $machines = $this->app->make(StateMachineRegistrar::class);
        $invoiceMachine = $this->app->make(InvoiceMachine::class);
        $machines->register(
            subjectType: 'invoice',
            modelClass: Invoice::class,
            edges: $invoiceMachine->transitions(
                resolve: fn (): InvoiceTransitionWriter => $this->app->make(InvoiceTransitionWriter::class),
            ),
        );
        $paymentMachine = $this->app->make(PaymentMachine::class);
        $machines->register(
            subjectType: 'payment',
            modelClass: Payment::class,
            edges: $paymentMachine->transitions(
                resolve: fn (): PaymentTransitionWriter => $this->app->make(PaymentTransitionWriter::class),
            ),
        );

        if ($this->app->runningInConsole()) {
            $this->commands([
                BilliumCutoverFenceCommand::class,
                BilliumInstallationPassportCommand::class,
                BilliumSpiWorkerCommand::class,
                RelayBillableUsageCommand::class,
                SealQuotaWindowCommand::class,
                MigrateLegacyCreditAccountsCommand::class,
                WriteBalanceCheckpointsCommand::class,
                BackfillLedgerSeqCommand::class,
                EscalateReservationsCommand::class,
                ResetGrantsCommand::class,
                AssignEntitlementCommand::class,
                SweepOverdueCommand::class,
                ProcessWebhooksCommand::class,
                ReconcileChainCommand::class,
                RunBillingDetectorsCommand::class,
            ]);
        }
        $this->callAfterResolving(Schedule::class, static function (Schedule $schedule): void {
            $schedule->command('billing:relay-billable-usage')->everyMinute()->withoutOverlapping();
            $schedule->command('edufy:outbox:sweep')->everyThirtySeconds()->withoutOverlapping();
            foreach (['billium:outbox:relay', 'billium:outbox:relay --commands'] as $command) {
                $schedule->command($command)->everyMinute()->withoutOverlapping()
                    ->before(static fn () => ConnectionHygiene::resetAll(app('db')))
                    ->after(static fn () => ConnectionHygiene::resetAll(app('db')));
            }
            $schedule->command('billing:checkpoints')->daily()->withoutOverlapping();
            $schedule->command('billing:reconcile:chain')->dailyAt('02:30')->withoutOverlapping();
            $schedule->command('billing:reservations:escalate')->everyFiveMinutes()->withoutOverlapping();
            $schedule->command('billing:grants:reset')->monthlyOn(dayOfMonth: 1, time: '00:05')->withoutOverlapping();
            $schedule->command('billing:invoices:sweep-overdue')->daily()->withoutOverlapping();
            $schedule->command('billing:webhooks:process')->everyMinute()->withoutOverlapping();
        });
        $registry = $this->app->make(LifecycleRegistrar::class);
        $registry->registerErasure(
            contour: 'bil_ledger',
            handler: BillingRetainHandler::class,
            models: [
                Entitlement::class,
                BalanceCheckpoint::class,
                PaymentWebhook::class,
            ],
            retentionBasis: 'Спутники ledger (entitlement, checkpoint, webhook inbox). Норма хранения P0.13 не названа; строки не удаляются вместе со счётом.',
        );
        BillingLifecycleHandlers::register(registry: $registry);

        $modulePath = dirname(__DIR__, 3);

        if (is_file($modulePath.'/routes.php')) {
            $this->loadRoutesFrom($modulePath.'/routes.php');
        }

        if (is_dir($modulePath.'/database/migrations')) {
            $this->loadMigrationsFrom($modulePath.'/database/migrations');
        }
    }

    /** Foreign consumer ports default to named CapabilityUnavailable adapters until their owning protocol is configured. */
    private function registerUnavailableAdapters(): void
    {
        $this->app->bind(SettingsPort::class, PolicySnapshotSettings::class);
        $this->app->bind(DataLifecycleRegistry::class, LocalDataLifecycleRegistry::class);
        $this->app->bindIf(PackageUsageSettlementPort::class, TarifflerBilliumUsageSettlement::class);
        $this->app->scoped(SettlePackageUsage::class, SettlePackageUsage::class);
        $this->app->scoped(QualifyBilliumMoneyCutover::class, QualifyBilliumMoneyCutover::class);
    }

    private function registerTariffler(): void
    {
        $this->app->bind(TariffCatalogPort::class, TariffCatalog::class);
        // ControLLM's provider contributes the package's ai.credits meter under its canonical slot key.
        ExtensionRegistrar::builtInFor($this->app, EdufyTarifflerPlugin::class);
        $this->app->scoped(EdufyAuthorityVerifier::class);
        $this->app->when([EdufyAuthorityVerifier::class, TarifflerSchoolPortalEntitlement::class])->needs(\Closure::class)->give(
            fn () => $this->billingProfileOwnerClient(...),
        );
        $this->app->bind(PreparedTarifflerReservePort::class, TarifflerReserveAdapter::class);
        $this->app->extend(AuthorityVerifier::class, static fn ($verifier, $app) => new QuotaHierarchyAuthority($verifier, $app->make(EdufyAuthorityVerifier::class),
            $app->make(EdufyCoverageEvidence::class), $app->make(VerifiedAuthorPort::class), $app->make(TarifflerPoolRefRepository::class)));
        $this->app->bind(BillingRouteSupport::class, EdufyQualifiedBillingRoute::class);
        $this->app->scoped(AuthorityRevocationConsumer::class);
        AuthorityRevocationConsumer::register($this->app);
        foreach ([OverageConsentHandlers::class, CreditPolicyHandlers::class, TariffManageHandlers::class, QuotaDelegationHandlers::class] as $handler) {
            $this->app->scoped($handler);
        }
    }

    /** the commerce owner boundary (contracts/commerce/http/v1). Operations are bound as they are served. */
    private function registerWire(): void
    {
        $this->mergeConfigFrom(dirname(__DIR__, 3).'/config/wire.php', 'commerce.wire');
        $this->app['config']->set('commerce.wire.billing_profile_grants', $this->app['config']->get(
            'commerce.wire.billing_profile_grants',
            json_decode(getenv('COMMERCE_BILLING_PROFILE_GRANTS') ?: '{}', true) ?? [],
        ));
        $this->app->scoped(BillingProfileHandlers::class, fn ($app): BillingProfileHandlers => new BillingProfileHandlers(
            $app->make(TenantContext::class),
            $app->make(UpsertBillingProfile::class),
            $app->make(ReadBillingProfile::class),
            $app->make(TransitionLegalEntityStatus::class),
            fn (string $owner): WireClient => $this->billingProfileOwnerClient($owner),
        ));
        $this->app->singleton(IdempotencyRegistry::class, fn () => new RetryableAtomicIdempotencyRegistry(new PostgresIdempotencyRegistry(
            query: static fn (string $sql, array $bindings): array => DB::select($sql, $bindings),
            inTransaction: static fn (): bool => DB::transactionLevel() > 0,
            transaction: static fn (callable $operation) => DB::transaction($operation),
            table: 'bil_wire_commands', owner: 'commerce',
        )));
        $this->app->singleton(WireKernel::class, function (): WireKernel {
            $catalog = new ContractCatalog($this->wireContractsDir());
            $handlers = new HandlerRegistry($catalog, 'commerce');
            $handlers->bind('commerce.billing_profiles.upsert', fn ($r) => $this->app->make(BillingProfileHandlers::class)->upsert($r), fn ($r): string => $this->app->make(BillingProfileHandlers::class)->authorizeCommand($r));
            $handlers->bind('commerce.billing_profiles.read', fn ($r) => $this->app->make(BillingProfileHandlers::class)->read($r));
            $handlers->bind('commerce.reservations.reserve', fn ($r) => $this->app->make(ReservationHandlers::class)->reserve($r), fn ($r): string => $this->app->make(ReservationHandlers::class)->authorizeCommand($r));
            $handlers->bind('commerce.reservations.capture', fn ($r) => $this->app->make(ReservationHandlers::class)->capture($r), fn ($r): string => $this->app->make(ReservationHandlers::class)->authorizeCommand($r));
            $handlers->bind('commerce.reservations.release', fn ($r) => $this->app->make(ReservationHandlers::class)->release($r), fn ($r): string => $this->app->make(ReservationHandlers::class)->authorizeCommand($r));
            $handlers->bind('commerce.reservations.renew', fn ($r) => $this->app->make(ReservationHandlers::class)->renew($r), fn ($r): string => $this->app->make(ReservationHandlers::class)->authorizeCommand($r));
            $handlers->bind('commerce.reservations.status', fn ($r) => $this->app->make(ReservationHandlers::class)->status($r));
            $registry = $this->app->make(IdempotencyRegistry::class);
            if (! $registry instanceof AtomicIdempotencyRegistry) {
                throw new WireException(ErrorCode::Unavailable);
            }
            $this->app->make(ReservationHandlers::class)->bindV2($handlers, $registry);
            $handlers->bind('commerce.entitlements.check', fn ($r) => $this->app->make(EntitlementHandlers::class)->check($r));
            $handlers->bind('commerce.credit_accounts.resolve', fn ($r) => $this->app->make(SchoolCreditReadHandlers::class)->resolve($r));
            $handlers->bind('commerce.ledger.read', fn ($r) => $this->app->make(SchoolCreditReadHandlers::class)->read($r));
            $handlers->bind('commerce.entitlements.check_many', fn ($r) => $this->app->make(BatchEntitlementHandlers::class)->check($r));
            $handlers->bind('commerce.documents.list', fn ($r) => $this->app->make(DocumentListHandlers::class)->handle($r));
            $handlers->bind('commerce.payments.reconcile', fn ($r) => $this->app->make(PaymentReconcileHandlers::class)->handle($r),
                fn ($r) => $this->app->make(PaymentReconcileHandlers::class)->authorize($r),
                prepare: fn ($r) => $this->app->make(PaymentReconcileHandlers::class)->prepare($r));
            foreach ([
                'commerce.overage_consents.manage' => OverageConsentHandlers::class,
                'commerce.credit_policies.manage' => CreditPolicyHandlers::class,
                'commerce.tariffs.manage' => TariffManageHandlers::class,
            ] as $operation => $handler) {
                $handlers->bind($operation,
                    fn ($r) => TariffManageHandlers::inCommand(fn () => $this->app->make($handler)->handle($r)),
                    fn ($r) => $this->app->make($handler)->authorize($r));
            }
            foreach (['assign', 'sublimit', 'transfer'] as $verb) {
                $handlers->bind(operationId: 'commerce.quota.delegations.'.$verb,
                    handler: fn ($r) => $this->app->make(QuotaDelegationHandlers::class)->handle($r),
                    authorize: fn ($r) => $this->app->make(QuotaDelegationHandlers::class)->authorize($r),
                    prepare: fn ($r, $hash, $actor) => $this->app->make(QuotaDelegationHandlers::class)->prepare($r, $hash, $actor));
            }
            foreach ($this->app->tagged('commerce.wire.handlers') as $contributor) {
                $contributor->bind($handlers);
            }
            $entries = config('commerce.wire.credentials');

            return new WireKernel(
                catalog: $catalog,
                owner: 'commerce',
                credentials: new CredentialStore('commerce', is_array($entries) ? $entries : [], $this->app->environment('production')),
                handlers: $handlers,
                registry: $registry,
            );
        });
    }

    private function registerBilliumDocumentPorts(): void
    {
        $bindings = config('edufy-billing-host.bindings');
        if ($bindings === null) {
            return;
        }

        // Billium activates its module capabilities during application booting.
        foreach ([
            'cutover_qualification' => BilliumCutoverQualificationPort::class,
            'credit_unit_capability_check' => CreditUnitCapabilityCheck::class,
            'credit_account_authority' => CreditAccountAuthorityPort::class,
            'usage_attribution' => UsageAttribution::class,
            'collection_consent' => CollectionConsentGuard::class,
            'rating_tax_snapshot' => TaxSnapshotPort::class,
            'document_tax_snapshot' => DocumentTaxSnapshotPort::class,
            'document_renderer' => DocumentRenderer::class,
            'document_storage' => DocumentStorage::class,
            'document_delivery' => EdufyEdoDocumentDelivery::class,
        ] as $key => $contract) {
            $class = $bindings[$key];
            $this->app->scoped($class);
            if ($contract !== $class) {
                $this->app->alias($class, $contract);
            }
        }
        $this->app->alias($bindings['usage_attribution'], SourceCompletenessIntake::class);
    }

    private function registerBilliumExecution(array $bindings): void
    {
        $this->app->scoped(BillingObservationTransport::class);
        // Ledger intake and the platform custody singleton must verify the same delivery.
        $this->app->singleton(AuthenticatedObservationContext::class, BillingObservationOrigin::class);
        $this->app->scoped(EdufyExecutionReadiness::class);
        foreach ([WriterAdmission::class, ExecutionReadiness::class, AdapterQualification::class, ExecutionOriginResolver::class] as $spi) {
            $this->app->alias(EdufyExecutionReadiness::class, $spi);
        }
        $this->app->scoped(EdufyDispatchEgress::class);
        $this->app->alias(EdufyDispatchEgress::class, DispatchEgress::class);
        $this->app->scoped(EdufyMerchantCredentials::class, static fn () => new EdufyMerchantCredentials(self::mountedExecutionKey('evidence')));
        $this->app->alias(EdufyMerchantCredentials::class, MerchantCredentials::class);
        $this->app->scoped(AtolFiscalDriver::class);
        $this->app->when(AtolFiscalDriver::class)->needs('$callbackKey')->give(static fn () => self::mountedExecutionKey('atol-callback'));
        $this->app->scoped(ProviderAbsenceVerifier::class, $bindings['absence_verifiers']['yookassa']);
        $this->app->scoped(PaymentDrivers::class, static fn () => new readonly class($bindings['payment_drivers']) implements PaymentDrivers
        {
            public function __construct(private array $drivers) {}

            public function resolve(string $driverId, string $contractVersion): PaymentDriver
            {
                if ($driverId === 'fake') {
                    FakeProviderGuard::assertAllowed();
                    $class = FakePaymentDriver::class;
                } else {
                    $class = $this->drivers[$driverId] ?? throw new LogicException('Unknown payment driver');
                }
                $driver = app($class);
                if ($driver->contractVersion() !== $contractVersion) {
                    throw new LogicException('Unknown payment driver version');
                }

                return $driver;
            }

            public function capabilities(MerchantRevision $merchant): CapabilitySnapshot
            {
                $cap = app(MerchantRegistry::class)->capabilities($merchant->capabilitySnapshotRef);
                if ($cap->merchantAccountRef !== $merchant->merchantAccountRef || $cap->digest !== $merchant->capabilityDigest
                    || $cap->driverId !== $merchant->driverId || $cap->driverContractVersion !== $merchant->driverContractVersion) {
                    throw new LogicException('Foreign merchant capabilities');
                }

                return $cap;
            }
        });
        $this->app->scoped(FiscalDrivers::class, static fn () => new readonly class($bindings['fiscal_drivers'] + ['yookassa' => $bindings['payment_drivers']['yookassa']]) implements FiscalDrivers
        {
            public function __construct(private array $drivers) {}

            public function supports(string $driverId, string $contractVersion): bool
            {
                return isset($this->drivers[$driverId]) && app($this->drivers[$driverId])->contractVersion() === $contractVersion;
            }

            public function resolve(string $driverId, string $contractVersion): FiscalDriver
            {
                if (! $this->supports($driverId, $contractVersion)) {
                    throw new LogicException('Unknown fiscal driver version');
                }

                return app($this->drivers[$driverId]);
            }
        });
    }

    private static function mountedExecutionKey(string $purpose): string
    {
        $file = config('edufy-billing-host.execution.directory').'/billing.'.$purpose.'.key';

        return is_file($file) ? rtrim((string) file_get_contents($file), "\r\n") : '';
    }

    private function registerBilliumRust(): void
    {
        $this->app['config']->set(
            'billium_rust',
            array_replace_recursive(
                EdufyBilliumRustConfig::defaults(),
                (array) $this->app['config']->get('billium_rust', []),
            ),
        );

        $this->app->scoped(EdufyBilliumRustConfig::class, static fn () => EdufyBilliumRustConfig::fromConfig());

        $this->app->singleton(SignedTransport::class, static function ($app): SignedTransport {
            $cfg = $app->make(EdufyBilliumRustConfig::class);

            return new SignedTransport(
                $app->make(Factory::class),
                $cfg->origin,
                $cfg->clientKid,
                $cfg->clientSeed,
                $cfg->serverKid,
                $cfg->serverPublicKey,
                $cfg->transportOptions(),
            );
        });

        foreach ([
            ReceivablesClient::class,
            CommercialClient::class,
            UsageClient::class,
            DocumentsClient::class,
            ExecutionTaskClient::class,
            CollectionClient::class,
            EventFeedClient::class,
            ReceiptRecoveryClient::class,
        ] as $client) {
            $this->app->bind($client);
        }

        $this->app->scoped(BilliumProjectionConsumer::class, static fn ($app) => new BilliumProjectionConsumer(
            DB::connection('commerce'), $app->make(EdufyBilliumRustConfig::class),
            static function (string $sellerRef, int $appliedSeq, int $limit) use ($app): array {
                EdufyDispatchEgress::assertTx0();

                return $app->make(EventFeedClient::class)->pullDomainEvents($sellerRef, $appliedSeq, $limit);
            },
        ));
        $this->app->scoped(RustPaymentReconcileAdapter::class, static fn ($app) => new RustPaymentReconcileAdapter(
            DB::connection(), $app->make(EdufyBilliumRustConfig::class),
            static function (string $sellerRef, string $paymentRef) use ($app): array {
                EdufyDispatchEgress::assertTx0();

                return $app->make(ExecutionTaskClient::class)->paymentStatusLive($sellerRef, $paymentRef);
            },
        ));
        // SealQuotaWindowCommand resolves this service only after the Tariffler manifest has been sealed.
        if ($this->app['config']->get('billium_rust.engine') === EdufyBilliumRustConfig::ENGINE_RUST) {
            $this->app->bind(PeriodBilling::class,
                static fn ($app) => $app->make(RustOverageUsageRelay::class));
        }

        $this->app->scoped(BilliumRustPaymentFacade::class, static fn ($app): BilliumRustPaymentFacade => new BilliumRustPaymentFacade(
            $app->make(ReceivablesClient::class),
            $app->make(ExecutionTaskClient::class),
            $app->make(ReceiptRecoveryClient::class),
            $app->make(EdufyBilliumRustConfig::class),
            $app->bound(TenantRuntime::class) ? $app->make(TenantRuntime::class) : null,
            $app->make(EventFeedClient::class),
            merchants: $app->bound(MerchantRegistry::class) ? $app->make(MerchantRegistry::class) : null,
            financialCaller: $app->bound(CheckoutFinancialCaller::class) ? $app->make(CheckoutFinancialCaller::class) : null,
        ));

        $this->app->scoped(AcquisitionSagaReconciler::class, static fn ($app): AcquisitionSagaReconciler => new AcquisitionSagaReconciler(
            $app->make(ReceivablesClient::class),
            $app->make(ExecutionTaskClient::class),
            $app->make(ReceiptRecoveryClient::class),
            $app->make(EdufyBilliumRustConfig::class),
            credentials: $app->bound(EdufyMerchantCredentials::class) ? $app->make(EdufyMerchantCredentials::class) : null,
            absenceVerifier: $app->bound(ProviderAbsenceVerifier::class) ? $app->make(ProviderAbsenceVerifier::class) : null,
        ));

        $this->app->scoped(PullHostSpiWorker::class, static function ($app): PullHostSpiWorker {
            $config = $app->make(EdufyBilliumRustConfig::class);
            $egress = $app->bound(EdufyDispatchEgress::class) ? $app->make(EdufyDispatchEgress::class) : null;
            $credentials = $app->bound(EdufyMerchantCredentials::class) ? $app->make(EdufyMerchantCredentials::class) : null;
            $fiscalDriver = ($egress !== null && $credentials !== null)
                ? PullHostSpiWorker::createRustFiscalDriver(
                    egress: $egress,
                    credentials: $credentials,
                    config: $config,
                    legacyStore: $app->bound(ExecutionStore::class)
                        ? $app->make(ExecutionStore::class)
                        : null,
                    legacyDocuments: $app->bound(LegalDocumentQueries::class)
                        ? $app->make(LegalDocumentQueries::class)
                        : null,
                    callbackKey: self::mountedExecutionKey('atol-callback'),
                )
                : ($app->bound(AtolFiscalDriver::class)
                    ? $app->make(AtolFiscalDriver::class)
                    : ($app->bound(FiscalDrivers::class) ? $app->make(FiscalDrivers::class)->resolve('atol', 'atol.v5') : null));

            return new PullHostSpiWorker(
                execution: $app->make(ExecutionTaskClient::class),
                config: $config,
                egress: $egress,
                renderer: $app->bound(DocumentRenderer::class)
                    ? $app->make(DocumentRenderer::class)
                    : ($app->bound(EdufyDocumentRenderer::class)
                        ? $app->make(EdufyDocumentRenderer::class)
                        : null),
                vault: $app->bound(HttpDocumentVaultClient::class) ? $app->make(HttpDocumentVaultClient::class) : null,
                fiscalDriver: $fiscalDriver,
                credentials: $credentials,
                merchants: $app->bound(MerchantRegistry::class) ? $app->make(MerchantRegistry::class) : null,
                writer: $app->bound(WriterAdmission::class) ? $app->make(WriterAdmission::class) : null,
                tenant: $app->bound(TenantRuntime::class) ? $app->make(TenantRuntime::class) : null,
                financialCaller: $app->bound(CheckoutFinancialCaller::class) ? $app->make(CheckoutFinancialCaller::class) : null,
                documents: $app->make(DocumentsClient::class),
            );
        });
    }

    private function registerBillium(): void
    {
        $bindings = config('edufy-billing-host.bindings');
        if ($bindings === null) {
            return;
        }
        $this->registerBilliumExecution($bindings);
        // Entering a tenant frame clears Laravel's scoped instances. Consumers resolved on
        // either side of that boundary must share the same frame-keyed checkout callers.
        $this->app->singleton(CheckoutFinancialCaller::class);
        foreach ([
            'caller_context' => CallerContext::class,
            'financial_session_admission' => FinancialSessionAdmission::class,
            'financial_session_authority_client' => FinancialSessionAuthorityClient::class,
            'financial_authority_evidence' => FinancialAuthorityEvidence::class,
            'event_publisher' => EventPublisher::class,
        ] as $key => $contract) {
            $class = $bindings[$key];
            $this->app->scoped($class);
            if ($contract !== $class) {
                $this->app->alias($class, $contract);
            }
        }
        $this->app->when($bindings['financial_authority_evidence'])->needs(\Closure::class)
            ->give(fn () => function (string $owner): WireClient {
                EdufyDispatchEgress::assertTx0();

                return $this->billingProfileOwnerClient($owner);
            });

        $this->app->scoped(HttpDocumentVaultClient::class, fn () => new HttpDocumentVaultClient(
            fn () => $this->ownerEndpoint('files'), new ContractCatalog($this->wireContractsDir()),
        ));
        $this->app->when(EdufyEdoDocumentDelivery::class)->needs(\Closure::class)
            ->give(fn () => fn () => $this->billingProfileOwnerClient('notifications'));

        $this->app->singleton(PublicEventDestinations::class,
            static fn () => EdufyBilliumEventPublisher::destinations());

        // The pinned runner passes the authenticated namespace in its transaction-local
        // set_config batch. Derive the host routing key on that same connection before its first write.
        $this->app['events']->listen(QueryExecuted::class, static function (QueryExecuted $event): void {
            if ($event->connectionName !== config('billium.connection') || $event->connection->transactionLevel() === 0
                || ! preg_match('/\ASELECT set_config\(\?, \?, true\)(?:, set_config\(\?, \?, true\))*\z/', $event->sql)) {
                return;
            }
            $settings = [];
            foreach (array_chunk($event->bindings, 2) as [$key, $value]) {
                $settings[$key] = $value;
            }
            if (! isset($settings['billium.installation_ref'], $settings['billium.environment'],
                $settings['billium.seller_ref'], $settings['billium.intent_owner_namespace'])) {
                return;
            }
            $scope = new RoutingScope($settings['billium.installation_ref'], $settings['billium.environment'],
                $settings['billium.seller_ref'], $settings['billium.intent_owner_namespace']);
            $event->connection->selectOne("SELECT set_config('billium.routing_scope_key', ?, true)", [$scope->key()], false);
        });

        // Ledger checks for legacy observations between its custody and economic roots. Scope
        // those reads independently while preserving the runner's own connection inside a root.
        $this->app->when(ParkedDrainer::class)->needs(DatabaseManager::class)->give(function ($app) {
            $scopeRead = fn (Connection $connection) => $this->scopedConnection($connection, fn () => $app->make(CallerContext::class)->current());

            return new class($app['db'], $app->make(BilliumOptions::class)->connectionName($app['db']->getDefaultConnection()), $scopeRead) extends DatabaseManager
            {
                public function __construct(private DatabaseManager $manager, private string $runtimeName, private \Closure $scopeRead) {}

                public function connection($name = null)
                {
                    $connection = $this->manager->connection($name);
                    if ($connection->getName() === $this->runtimeName && $connection->transactionLevel() === 0) {
                        return ($this->scopeRead)($connection);
                    }

                    return $connection;
                }
            };
        });

        foreach ([OutboxRelay::class, CommandOutboxRelay::class] as $relay) {
            $this->app->extend($relay, function ($original, $app) use ($relay) {
                $options = $app->make(BilliumOptions::class);
                $connection = $this->scopedConnection($app['db']->connection($options->connection), fn () => $app->make(CallerContext::class)->relayCaller());
                $publisher = $relay === CommandOutboxRelay::class ? $app->make(BillingObservationTransport::class) : $app->make(EventPublisher::class);

                return new $relay($connection, $publisher, $options->outbox->claimSeconds,
                    $options->outbox->deliveryBackoffSeconds, $options->outbox->deliveryBudget);
            });
        }
    }

    /** The upstream relay claims inside a transaction and acknowledges in autocommit. Give
     * each database step its own seller scope while leaving the intervening publish at Tx0. */
    private function scopedConnection(Connection $runtime, \Closure $caller): Connection
    {
        return new class($runtime, $caller) extends Connection
        {
            public function __construct(private Connection $runtime, private \Closure $caller)
            {
                $this->setQueryGrammar($runtime->getQueryGrammar());
                $this->setPostProcessor($runtime->getPostProcessor());
            }

            public function getPdo()
            {
                return $this->runtime->getPdo();
            }

            public function transactionLevel()
            {
                return $this->runtime->transactionLevel();
            }

            public function transaction(\Closure $callback, $attempts = 1)
            {
                $caller = ($this->caller)();

                return $this->runtime->transaction(function () use ($caller, $callback) {
                    RlsSessionContext::apply($this->runtime, $caller);

                    return $callback($this);
                }, $attempts);
            }

            public function select($query, $bindings = [], $useReadPdo = true, array $fetchUsing = [])
            {
                if ($this->transactionLevel() === 0) {
                    return $this->transaction(fn () => $this->runtime->select($query, $bindings, false, $fetchUsing));
                }

                return $this->runtime->select($query, $bindings, false, $fetchUsing);
            }

            public function update($query, $bindings = [])
            {
                if ($this->transactionLevel() === 0) {
                    return $this->transaction(fn () => $this->runtime->update($query, $bindings));
                }

                return $this->runtime->update($query, $bindings);
            }
        };
    }

    private function segmentOwnerClient(string $owner): WireClient
    {
        try {
            return $this->billingProfileOwnerClient($owner);
        } catch (WireException|WireConfigurationError) {
            throw new CapabilityUnavailable('commerce.actor_segment.resolve', $owner, 'wire.unavailable');
        }
    }

    private function billingProfileOwnerClient(string $owner): WireClient
    {
        return new WireClient(new ContractCatalog($this->wireContractsDir()), $this->ownerEndpoint($owner));
    }

    private function ownerEndpoint(string $owner): OwnerEndpoint
    {
        $prefix = 'COMMERCE_'.strtoupper($owner);
        $url = getenv($prefix.'_URL');
        $credential = getenv($prefix.'_CREDENTIAL');
        if (! is_string($url) || $url === '' || ! is_string($credential) || strlen($credential) < 32) {
            throw new WireException(ErrorCode::Forbidden);
        }

        return new OwnerEndpoint('commerce', $owner, $url, $credential, ! $this->app->environment('production'));
    }

    private function wireContractsDir(): string
    {
        $fromEnv = getenv('EDUFY_WIRE_CONTRACTS');
        if (is_string($fromEnv) && is_dir($fromEnv.'/_shared')) {
            return $fromEnv;
        }
        $candidate = dirname(base_path(), 2).'/contracts';

        return is_dir($candidate.'/_shared') ? $candidate : dirname(__DIR__, 6).'/contracts';
    }
}

final readonly class TarifflerReserveAdapter implements PreparedTarifflerReservePort
{
    public function __construct(private ReserveUsage $usage, private EdufyAuthorityVerifier $authority,
        private TarifflerPoolRefRepository $pools) {}

    public function prepareReserve(CommandIdentity $identity, AccessQuery $query, string $meter, string $maximum): PreparedReserveCommand
    {
        return new PreparedReserveCommand($this->authority->forCommand($identity,
            fn () => $this->usage->prepareReserve($identity, $query, $meter, $maximum)));
    }

    public function executePreparedReserve(PostgresConnection $db, PreparedReserveCommand $prepared): ReservationReceipt
    {
        foreach ($prepared->command->proof?->evidences ?? [] as $head) {
            if ($head->authorityRef == AuthorityRevocationConsumer::authority('quota_topup')) {
                $db->table('trf_spaces')->where('id', $prepared->command->identity->space->externalId)->sharedLock()->firstOrFail();
                if (! $this->pools->hasVerifiedProfile($head->streamScopeRef, lock: true)) {
                    throw new WireException(ErrorCode::Forbidden);
                }
            }
        }

        return $this->usage->executePreparedReserve($db, $prepared->command);
    }
}

/** Tie shared region/network edges to the same live school profile and jurisdiction checked for spending. */
final readonly class QuotaHierarchyAuthority implements AuthorityVerifier
{
    public function __construct(private AuthorityVerifier $inner,
        private EdufyAuthorityVerifier $owner, private EdufyCoverageEvidence $heads,
        private VerifiedAuthorPort $tutors, private TarifflerPoolRefRepository $pools) {}

    public function verify(AccessQuery $query, string $action, ?string $operationKey = null): AuthorityProof
    {
        if (DB::transactionLevel() > 0) {
            // The ministry explanation carries a previously authorized snapshot.
            return $this->inner->verify($query, $action, $operationKey);
        }
        $subject = $query;
        if ($query->serviceContext === 'school_lesson' && $query->beneficiary->type === 'tutor'
            && $query->seller?->type === 'school' && $query->actor->externalId === $query->beneficiary->externalId
            && $this->tutors->isVerifiedAuthorForUser($query->actor->externalId)) {
            $subject = new AccessQuery($query->space, $query->actor, $query->seller, $query->featureKey, $query->serviceContext);
        }
        $proof = $this->inner->verify($subject, $action, $operationKey);
        $evidence = $proof->evidences;
        foreach ($proof->evidences as $item) {
            if ($item->authorityRef != AuthorityRevocationConsumer::authority('ministry_delegation')
                || $item->outcome !== EvidenceOutcome::Allow) {
                continue;
            }
            $profile = $this->owner->schoolProfile($item->streamScopeRef->externalId);
            $previous = $item->subjectScopeRef;
            $profileHead = array_find($proof->evidences, static fn ($head) => $head->authorityRef == AuthorityRevocationConsumer::authority('billing_profile') && $head->streamScopeRef == $item->streamScopeRef);
            if ($profile['ministry_id'] !== $previous->externalId || $profileHead?->expectedEpoch !== 2 * $profile['billing_profile_revision']) {
                throw new WireException(ErrorCode::Forbidden);
            }
            if ($profile['billing_mode'] === 'delegated_plus_topup' && $this->pools->hasVerifiedProfile($item->streamScopeRef)) {
                $school = $item->streamScopeRef;
                $evidence[] = $this->link($query, $item, 'quota_topup', $school, $school);
            }
            foreach (['region', 'network'] as $level) {
                if (! isset($profile[$level.'_id'])) {
                    continue;
                }
                $node = new Ref('edufy', $level, $profile[$level.'_id']);
                // The school-specific, revisioned profile head in the original proof fences these structural links.
                $evidence[] = $this->link($query, $item, 'quota_hierarchy', $previous, $node);
                $previous = $node;
            }
        }

        return new AuthorityProof($action, $query->actor, $query->beneficiary,
            $query->serviceContext, $operationKey, $evidence);
    }

    private function link(AccessQuery $query, AuthorityEvidence $observed, string $kind, Ref $stream, Ref $subject): AuthorityEvidence
    {
        $head = $this->heads->attest($query, $observed->scope, $kind, $stream, $subject, 0, true);

        return new AuthorityEvidence($head->authorityRef, $stream, $subject, $head->expectedEpoch, $head->minimumSourceSeq,
            $head->checkedAt, min($head->validUntil, $observed->validUntil), $observed->scope, $head->outcome, $observed->digest);
    }
}

final class EdufyTarifflerPlugin implements ExtensionPlugin
{
    public function manifest(): PluginManifest
    {
        return new PluginManifest(id: 'edufy.tariffler', requires: ['tariffler.quotas', 'controllm.tariffler'], databases: ['pgsql']);
    }

    public function register(PluginRegistrar $registrar): void
    {
        $registrar->contributeSlot(MeterDefinition::class, 'tutor.seconds', TutorSecondsMeterDefinition::class,
            priority: 0, key: 'tutor.seconds@v1');
        foreach ([
            'edufy.messenger_policy' => EdufyMessengerPolicyEvaluator::class,
            'edufy.social_policy' => EdufySocialPolicyEvaluator::class,
            'edufy.ai_credits_policy' => EdufyAiCreditsPolicyEvaluator::class,
        ] as $id => $class) {
            $registrar->contributeSlot(FeatureEvaluator::class, $id, $class, priority: 0, key: $id.'@1');
        }
    }
}

final class FakeProviderGuard
{
    public static function assertAllowed(): void
    {
        if (app()->environment('production') || config('app.env') === 'production' || config('edufy-billing-host.environment') === 'live') {
            throw new LogicException('production_fake_forbidden');
        }
    }
}

/** Controllable uncertain transport for local recovery drills. It cannot certify provider absence. */
final class FakePaymentDriver implements PaymentDriver
{
    public function __construct()
    {
        FakeProviderGuard::assertAllowed();
    }

    public function contractVersion(): string
    {
        return 'fake.v1';
    }

    private function uncertain(): ProviderLookupResult
    {
        FakeProviderGuard::assertAllowed();
        EdufyDispatchEgress::assertTx0();

        return YooKassaPaymentDriver::unknown('simulated_transport_timeout');
    }

    public function execute(DriverRequest $driverRequest): ProviderLookupResult
    {
        return $this->uncertain();
    }

    public function authorize(DriverRequest $driverRequest): ProviderLookupResult
    {
        return $this->uncertain();
    }

    public function capture(DriverRequest $driverRequest): ProviderLookupResult
    {
        return $this->uncertain();
    }

    public function voidAuthorization(DriverRequest $driverRequest): ProviderLookupResult
    {
        return $this->uncertain();
    }

    public function refund(DriverRequest $driverRequest): ProviderLookupResult
    {
        return $this->uncertain();
    }

    public function lookup(LookupRequest $lookupRequest): ProviderLookupResult
    {
        return $this->uncertain();
    }

    public function inventory(MerchantRevision $merchantRevision, ResolvedCredentials $resolvedCredentials, \DateTimeImmutable $from, ?string $cursor): InventoryPage
    {
        FakeProviderGuard::assertAllowed();
        EdufyDispatchEgress::assertTx0();

        return new InventoryPage([], null, null, false, $merchantRevision->merchantAccountRef, 'fake');
    }

    public function normalize(ProviderEvidence $providerEvidence, CapabilitySnapshot $capabilitySnapshot): MaterialSnapshot
    {
        throw new LogicException('Simulated timeout provides no material evidence');
    }
}

/** Resolve the authenticated transport in the current delivery scope, including for singleton receivers. */
final class BillingObservationOrigin implements AuthenticatedObservationContext
{
    public function assertOrigin(Caller $caller, FinancialScope $scope, \stdClass $payload, string $proofDigest): array
    {
        return app(BillingObservationTransport::class)->assertOrigin($caller, $scope, $payload, $proofDigest);
    }
}

/** Local handoff between the committed execution outbox and the ledger's qualified observation receiver. */
final class BillingObservationTransport implements AuthenticatedObservationContext, QualifiedFactualCommandPublisher
{
    private ?array $delivery = null;

    public function __construct(private readonly EdufyMerchantCredentials $authority, private readonly EventPublisher $events,
        private readonly TenantRuntime $tenants, private readonly TransportObservationContext $otherOrigins) {}

    public function publish(string $destinationRef, array $message): void
    {
        $this->events->publish($destinationRef, $message);
    }

    public function publishQualified(string $destinationRef, array $message, FinancialScope $scope): void
    {
        EdufyDispatchEgress::assertTx0();
        $digest = FactualCommandBinding::digest($destinationRef, $message, $scope);
        // The independent source pins the original owner, root, producer lineage and exact payload.
        $grant = $this->authority->claims('observation', [$destinationRef, $scope, $message['commandRef'], $digest]);
        $tenant = EdufyExecutionReadiness::sellerSelection($scope->sellerRef);
        $this->tenants->run($tenant, new Purpose('billing:observation'), function () use ($message, $scope, $digest, $grant): void {
            $caller = app(CallerContext::class)->current();
            $receiver = app(self::class);
            if ($receiver->delivery !== null || ! $scope->permits($caller, $scope->intentOwnerNamespace, $scope->sourceAuthority)
                || $caller->sourceAuthorities !== [$scope->sourceAuthority] || $caller->intentOwnerNamespaces !== [$scope->intentOwnerNamespace]) {
                throw new LogicException('Observation requires its isolated financial caller');
            }
            $receiver->delivery = ['caller' => $caller, 'scope' => $scope, 'proof' => $digest, 'expiresAt' => $grant['expiresAt'],
                'command' => $message['commandRef'], 'payloadDigest' => $message['payloadDigest']];
            try {
                app(QualifiedObservationApplier::class)->applyQualified((new Codec)->canonicalize($message['payload']), $scope, $digest);
            } finally {
                $receiver->delivery = null;
            }
        });
    }

    public function assertOrigin(Caller $caller, FinancialScope $scope, \stdClass $payload, string $proofDigest): array
    {
        if ($this->delivery === null) {
            return $this->otherOrigins->assertOrigin($caller, $scope, $payload, $proofDigest);
        }
        $d = $this->delivery;
        if ($d['caller'] != $caller || $d['scope'] != $scope || $d['expiresAt'] <= time() || ! hash_equals($d['proof'], $proofDigest)
            || ! hash_equals($d['payloadDigest'], 'sha256:'.hash('sha256', (new Codec)->canonicalize($payload)))) {
            throw new LogicException('Observation differs from the authenticated delivery');
        }

        return ['commandRef' => $d['command'], 'bindingDigest' => $d['proof']];
    }
}

foreach ([
    'TarifflerReserveAdapter',
    'QuotaHierarchyAuthority',
    'EdufyTarifflerPlugin',
    'FakeProviderGuard',
    'FakePaymentDriver',
    'BillingObservationOrigin',
    'BillingObservationTransport',
] as $legacyClass) {
    $fqcn = __NAMESPACE__.'\\'.$legacyClass;
    $alias = 'Billing\\'.$legacyClass;
    if (! class_exists($alias, false)) {
        class_alias($fqcn, $alias);
    }
}
