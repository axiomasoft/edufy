<?php

declare(strict_types=1);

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
use Billing\Infrastructure\BilliumRust\AcquisitionSagaReconciler;
use Billing\Infrastructure\BilliumRust\AtolFiscalClient;
use Billing\Infrastructure\BilliumRust\BankStatementImporter;
use Billing\Infrastructure\BilliumRust\BankTransferReconciler;
use Billing\Infrastructure\BilliumRust\BilliumProjectionConsumer;
use Billing\Infrastructure\BilliumRust\BilliumQualifiedMoneyAdapter;
use Billing\Infrastructure\BilliumRust\BilliumRustPaymentFacade;
use Billing\Infrastructure\BilliumRust\EdufyBilliumRustConfig;
use Billing\Infrastructure\BilliumRust\EdufyCreditAccountAuthority;
use Billing\Infrastructure\BilliumRust\FiscalPolicyResolver;
use Billing\Infrastructure\BilliumRust\HostAuthorityCredentials;
use Billing\Infrastructure\BilliumRust\ProviderHttpEgress;
use Billing\Infrastructure\BilliumRust\PullHostSpiWorker;
use Billing\Infrastructure\BilliumRust\RenewalConsentGuard;
use Billing\Infrastructure\BilliumRust\RustOverageUsageRelay;
use Billing\Infrastructure\BilliumRust\RustPaymentReconcileAdapter;
use Billing\Infrastructure\BilliumRust\SellerTaxInputResolver;
use Billing\Infrastructure\BilliumRust\SellerTenantSelection;
use Billing\Infrastructure\BilliumRust\TransactionGuard;
use Billing\Infrastructure\BilliumRust\UsageMetricCatalog;
use Billing\Infrastructure\BilliumRust\YooKassaAbsenceVerifier;
use Billing\Infrastructure\BilliumRust\YooKassaClient;
use Billing\Infrastructure\Clients\Files\HttpDocumentVaultClient;
use Billing\Infrastructure\Contracts\BillingCommerceFulfillmentAdapter;
use Billing\Infrastructure\Contracts\BillingRefundAuthorizationAdapter;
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
use Billing\Infrastructure\Tariffler\Relay\DeliveryStore;
use Billing\Infrastructure\Tariffler\Relay\SourceWindowCloseConsumer;
use Billing\Infrastructure\Tariffler\Relay\WindowPublisher;
use Billing\Infrastructure\Tariffler\TariffCatalog;
use Billing\Infrastructure\Tariffler\TarifflerBilliumUsageSettlement;
use Billing\Infrastructure\Tariffler\TarifflerPoolRefRepository;
use Billing\Infrastructure\Tariffler\TarifflerSchoolPortalEntitlement;
use Billing\Infrastructure\Tariffler\TutorSecondsMeterDefinition;
use Billing\Infrastructure\Tenancy\BillingTenantSqlExemption;
use Billing\Presentation\Console\AssignEntitlementCommand;
use Billing\Presentation\Console\BackfillLedgerSeqCommand;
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
use Billium\Laravel\CollectionClient;
use Billium\Laravel\CommercialClient;
use Billium\Laravel\DocumentsClient;
use Billium\Laravel\EventFeedClient;
use Billium\Laravel\ExecutionTaskClient;
use Billium\Laravel\ReceiptRecoveryClient;
use Billium\Laravel\ReceivablesClient;
use Billium\Laravel\UsageClient;
use Billium\Laravel\Wire\SignedTransport;
use Edufy\Kernel\Lifecycle\LifecycleRegistrar;
use Edufy\Kernel\StateMachine\StateMachineRegistrar;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantSqlOwnerExemptions;
use Edufy\Runtime\CapabilityUnavailable;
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
        $this->app->scoped(BillingPaymentPort::class, BilliumRustPaymentFacade::class);
        $this->app->scoped(CommerceFulfillmentPort::class, BillingCommerceFulfillmentAdapter::class);
        $this->app->scoped(RefundAuthorizationPort::class, BillingRefundAuthorizationAdapter::class);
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
        if ($this->app->runningInConsole()) {
            Artisan::command('billing:project-billium {seller}', function (string $seller): int {
                return app(TenantRuntime::class)->run(SellerTenantSelection::forSeller($seller), new Purpose('billing:projections'),
                    static function () use ($seller): int {
                        app(BilliumProjectionConsumer::class)->consume($seller);

                        return 0;
                    });
            })->purpose('Apply one seller page to the Commerce projections and carrier outbox');

            Artisan::command('commerce.payments.reconcile {seller} {account} {invoice} {buyerInn} {amountMinor} {operation}',
                function (string $seller, string $account, string $invoice, string $buyerInn, string $amountMinor, string $operation): int {
                    $selection = SellerTenantSelection::forSeller($seller);

                    return app(TenantRuntime::class)->run($selection, new Purpose('billing:reconcile'),
                        static fn (): int => app(BankTransferReconciler::class)->reconcile(
                            $seller,
                            $account,
                            $invoice,
                            $buyerInn,
                            (int) $amountMinor,
                            $operation,
                        ) ? 0 : 1);
                })->purpose('Reconcile an issued bank-transfer invoice against its authenticated bank statement');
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

        $this->app->scoped(ProviderHttpEgress::class);
        $this->app->scoped(FiscalPolicyResolver::class);
        $this->app->scoped(BankStatementImporter::class);
        $this->app->scoped(RenewalConsentGuard::class);
        $this->app->scoped(SellerTaxInputResolver::class);
        $this->app->scoped(UsageMetricCatalog::class);
        $this->app->scoped(HostAuthorityCredentials::class, static fn () => new HostAuthorityCredentials(self::mountedExecutionKey('evidence')));
        $this->app->scoped(AtolFiscalClient::class, static fn ($app): AtolFiscalClient => new AtolFiscalClient(
            $app->make(ProviderHttpEgress::class),
            $app->make(FiscalPolicyResolver::class),
            self::mountedExecutionKey('atol-callback'),
        ));
        $this->app->scoped(YooKassaClient::class);
        $this->app->scoped(YooKassaAbsenceVerifier::class);
        $this->app->scoped(BankTransferReconciler::class);
        $this->app->scoped(HttpDocumentVaultClient::class, fn () => new HttpDocumentVaultClient(
            fn () => $this->ownerEndpoint('files'), new ContractCatalog($this->wireContractsDir()),
        ));
        $this->app->scoped(BilliumCutoverQualificationPort::class, BilliumQualifiedMoneyAdapter::class);
        $this->app->scoped(CreditAccountAuthorityPort::class, EdufyCreditAccountAuthority::class);
        $this->app->scoped(RustOverageUsageRelay::class);
        $this->app->scoped(WindowPublisher::class);

        $this->app->scoped(BilliumProjectionConsumer::class, static fn ($app) => new BilliumProjectionConsumer(
            DB::connection('commerce'), $app->make(EdufyBilliumRustConfig::class),
            static function (string $sellerRef, int $appliedSeq, int $limit) use ($app): array {
                TransactionGuard::assertTx0();
                $epoch = $app->make(EdufyBilliumRustConfig::class)->authorityEpochFor($sellerRef);

                return $app->make(EventFeedClient::class)->pullDomainEvents($sellerRef, $appliedSeq, $epoch, $limit);
            },
        ));
        $this->app->scoped(RustPaymentReconcileAdapter::class, static fn ($app) => new RustPaymentReconcileAdapter(
            DB::connection(), $app->make(EdufyBilliumRustConfig::class),
            static function (string $sellerRef, string $paymentRef) use ($app): array {
                TransactionGuard::assertTx0();
                $epoch = $app->make(EdufyBilliumRustConfig::class)->authorityEpochFor($sellerRef);

                return $app->make(ExecutionTaskClient::class)->paymentStatusLive($sellerRef, $paymentRef, $epoch);
            },
        ));

        $this->app->scoped(BilliumRustPaymentFacade::class, static fn ($app): BilliumRustPaymentFacade => new BilliumRustPaymentFacade(
            $app->make(ReceivablesClient::class),
            $app->make(ExecutionTaskClient::class),
            $app->make(ReceiptRecoveryClient::class),
            $app->make(EdufyBilliumRustConfig::class),
            $app->bound(TenantRuntime::class) ? $app->make(TenantRuntime::class) : null,
            $app->make(EventFeedClient::class),
        ));

        $this->app->scoped(AcquisitionSagaReconciler::class, static fn ($app): AcquisitionSagaReconciler => new AcquisitionSagaReconciler(
            $app->make(ReceivablesClient::class),
            $app->make(ExecutionTaskClient::class),
            $app->make(ReceiptRecoveryClient::class),
            $app->make(EdufyBilliumRustConfig::class),
            credentials: $app->make(HostAuthorityCredentials::class),
            absenceVerifier: $app->make(YooKassaAbsenceVerifier::class),
        ));

        $this->app->scoped(PullHostSpiWorker::class, static fn ($app): PullHostSpiWorker => new PullHostSpiWorker(
            execution: $app->make(ExecutionTaskClient::class),
            config: $app->make(EdufyBilliumRustConfig::class),
            egress: $app->make(ProviderHttpEgress::class),
            vault: $app->make(HttpDocumentVaultClient::class),
            atol: $app->make(AtolFiscalClient::class),
            credentials: $app->make(HostAuthorityCredentials::class),
            tenant: $app->bound(TenantRuntime::class) ? $app->make(TenantRuntime::class) : null,
            documents: $app->make(DocumentsClient::class),
        ));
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
        return new PluginManifest(id: 'edufy.tariffler', requires: ['tariffler.quotas', 'axiomasoft.controllm-tariffler'], databases: ['pgsql']);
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

foreach ([
    'TarifflerReserveAdapter',
    'QuotaHierarchyAuthority',
    'EdufyTarifflerPlugin',
    'FakeProviderGuard',
] as $legacyClass) {
    $fqcn = __NAMESPACE__.'\\'.$legacyClass;
    $alias = 'Billing\\'.$legacyClass;
    if (! class_exists($alias, false)) {
        class_alias($fqcn, $alias);
    }
}
