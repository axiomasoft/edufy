<?php

namespace Billing;

use Billing\Application\Alerts\BurnRateAlerts;
use Billing\Application\Alerts\LowBalanceAlerts;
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
use Billing\Application\Reconciliation\ChainBreakIncident;
use Billing\Application\Reconciliation\ReconcileChain;
use Billing\Application\Topup\AutoTopupGuard;
use Billing\Application\Topup\RunAutoTopup;
use Billing\Application\Webhooks\ProcessWebhookEvent;
use Billing\Application\Webhooks\ReceiveProviderWebhook;
use Billing\Application\Webhooks\WebhookProcessingObserver;
use Billing\Contracts\CreditAccountAuthorityPort;
use Billing\Contracts\CreditAccountResolver;
use Billing\Contracts\CreditGate;
use Billing\Contracts\CreditLedger;
use Billing\Contracts\CreditLedgerQuery;
use Billing\Contracts\EntitlementPort;
use Billing\Contracts\PaymentProviderPort;
use Billing\Contracts\Segments\ActorSegmentResolver;
use Billing\Contracts\Segments\VerifiedAuthorPort;
use Billing\Domain\Fsm\InvoiceMachine;
use Billing\Domain\Fsm\PaymentMachine;
use Billing\Domain\Models\Invoice;
use Billing\Domain\Models\Payment;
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
use Billing\Infrastructure\Tenancy\BillingTenantSqlExemption;
use Billing\Infrastructure\Tenancy\BillingBilliumCarrierRule;
use Billing\Infrastructure\Billium\Documents\EdufyEdoDocumentDelivery;
use Billing\Infrastructure\Billium\Runtime\FinancialSessionAuthorityClient;
use Billing\Infrastructure\Clients\Files\HttpDocumentVaultClient;
use Billium\Core\Configuration\BilliumOptions;
use Billium\Core\Contracts\Runtime\CallerContext;
use Billium\Core\Contracts\Runtime\EventPublisher;
use Billium\Core\Contracts\Runtime\FinancialAuthorityEvidence;
use Billium\Core\Contracts\Runtime\FinancialSessionAdmission;
use Billium\Core\Database\RlsSessionContext;
use Billium\Documents\Contracts\DocumentRenderer;
use Billium\Documents\Contracts\DocumentStorage;
use Billium\Documents\Contracts\DocumentTaxSnapshotPort;
use Billium\Rating\Contracts\TaxSnapshotPort;
use Billium\Platform\Data\Migration\RoutingScope;
use Billium\Platform\Internal\CommandOutbox\CommandOutboxRelay;
use Billium\Platform\Internal\Outbox\OutboxRelay;
use Edufy\Kernel\Tenancy\TenantSqlCarrierPolicies;
use Edufy\Runtime\Database\ConnectionHygiene;
use Illuminate\Database\Connection;
use Illuminate\Database\Events\QueryExecuted;
use Billing\Infrastructure\Unavailable\Domain\UnavailableCreditAccountAuthority;
use Billing\Presentation\Console\AssignEntitlementCommand;
use Billing\Presentation\Console\BackfillLedgerSeqCommand;
use Billing\Presentation\Console\EscalateReservationsCommand;
use Billing\Presentation\Console\ProcessWebhooksCommand;
use Billing\Presentation\Console\ReconcileChainCommand;
use Billing\Presentation\Console\ResetGrantsCommand;
use Billing\Presentation\Console\RunBillingDetectorsCommand;
use Billing\Presentation\Console\SweepOverdueCommand;
use Billing\Presentation\Console\WriteBalanceCheckpointsCommand;
use Billing\Presentation\Internal\BillingProfileHandlers;
use Billing\Presentation\Internal\EntitlementHandlers;
use Billing\Presentation\Internal\ReservationHandlers;
use Edufy\Kernel\Lifecycle\LifecycleRegistrar;
use Edufy\Kernel\StateMachine\StateMachineRegistrar;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantSqlOwnerExemptions;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Wire\Client\OwnerEndpoint;
use Edufy\Wire\Client\WireClient;
use Edufy\Wire\Contracts\ContractCatalog;
use Edufy\Wire\ErrorCode;
use Edufy\Wire\Server\CredentialStore;
use Edufy\Wire\Server\HandlerRegistry;
use Edufy\Wire\Server\IdempotencyRegistry;
use Edufy\Wire\Server\PostgresIdempotencyRegistry;
use Edufy\Wire\Server\WireKernel;
use Edufy\Wire\WireConfigurationError;
use Edufy\Wire\WireException;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\ServiceProvider;
use LogicException;

// Contracts is the only public module surface. Neighbor modules depend on Contracts,
// not this module's Application. Operations are verb+object without an Action suffix; Services stay internal.
final class BillingServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->scopedIf(VerifiedAuthorPort::class, UnavailableVerifiedAuthorPort::class);
        $this->app->scoped(ActorSegmentResolver::class, EdufyActorSegmentResolver::class);
        $this->app->when(EdufyActorSegmentResolver::class)->needs(\Closure::class)->give(
            fn () => $this->segmentOwnerClient(...),
        );
        $this->registerBillium();
        $this->registerUnavailableAdapters();
        $this->registerWire();
        $modulePath = dirname(__DIR__);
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
        $this->app->scoped(ConfirmPayment::class, ConfirmPayment::class);
        $this->app->scoped(RefundPayment::class, RefundPayment::class);
        $this->app->scoped(ReceiveProviderWebhook::class, ReceiveProviderWebhook::class);
        $this->app->scoped(WebhookProcessingObserver::class, WebhookProcessingObserver::class);
        $this->app->scoped(ProcessWebhookEvent::class, ProcessWebhookEvent::class);
        $this->app->scoped(AutoTopupGuard::class, AutoTopupGuard::class);
        $this->app->scoped(RunAutoTopup::class, RunAutoTopup::class);
        $this->app->scoped(NullPaymentProvider::class, NullPaymentProvider::class);
        $this->app->scoped(ManualPaymentProvider::class, ManualPaymentProvider::class);
        $this->app->scoped(FakePaymentProvider::class, FakePaymentProvider::class);
        $this->app->scoped(PaymentProviderManager::class, PaymentProviderManager::class);
        $this->app->scoped(PaymentProviderPort::class, PaymentProviderManager::class);
        $this->app->scoped(InvoiceNumberGenerator::class, InvoiceNumberGenerator::class);
    }

    public function boot(): void
    {
        $this->registerBilliumDocumentPorts();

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
                Domain\Models\Entitlement::class,
                Domain\Models\BalanceCheckpoint::class,
                Domain\Models\PaymentWebhook::class,
            ],
            retentionBasis: 'Спутники ledger (entitlement, checkpoint, webhook inbox). Норма хранения P0.13 не названа; строки не удаляются вместе со счётом.',
        );
        BillingLifecycleHandlers::register(registry: $registry);

        $modulePath = dirname(__DIR__);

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
        $this->app->bind(CreditAccountAuthorityPort::class, UnavailableCreditAccountAuthority::class);
        $this->app->bindIf(Contracts\PackageUsageSettlementPort::class, Infrastructure\Unavailable\Domain\UnavailablePackageUsageSettlement::class);
        $this->app->scoped(Application\Reservations\SettlePackageUsage::class, Application\Reservations\SettlePackageUsage::class);
        $this->app->bindIf(Contracts\Cutover\BilliumCutoverQualificationPort::class, Infrastructure\Unavailable\Domain\UnavailableBilliumCutoverQualification::class);
        $this->app->scoped(Application\Cutover\QualifyBilliumMoneyCutover::class, Application\Cutover\QualifyBilliumMoneyCutover::class);
    }

    /** the commerce owner boundary (contracts/commerce/http/v1). Operations are bound as they are served. */
    private function registerWire(): void
    {
        $this->mergeConfigFrom(dirname(__DIR__).'/config/wire.php', 'commerce.wire');
        $this->app['config']->set('commerce.wire.billing_profile_grants', $this->app['config']->get(
            'commerce.wire.billing_profile_grants',
            json_decode(getenv('COMMERCE_BILLING_PROFILE_GRANTS') ?: '{}', true) ?? [],
        ));
        $this->app->scoped(BillingProfileHandlers::class, fn ($app): BillingProfileHandlers => new BillingProfileHandlers(
            $app->make(TenantContext::class),
            $app->make(Application\Profiles\UpsertBillingProfile::class),
            $app->make(Application\Profiles\ReadBillingProfile::class),
            $app->make(Application\Profiles\TransitionLegalEntityStatus::class),
            fn (string $owner): WireClient => $this->billingProfileOwnerClient($owner),
        ));
        $this->app->singleton(IdempotencyRegistry::class, fn () => new PostgresIdempotencyRegistry(
            query: static fn (string $sql, array $bindings): array => DB::select($sql, $bindings),
            inTransaction: static fn (): bool => DB::transactionLevel() > 0,
            transaction: static fn (callable $operation) => DB::transaction($operation),
            table: 'bil_wire_commands', owner: 'commerce',
        ));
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
            $handlers->bind('commerce.entitlements.check', fn ($r) => $this->app->make(EntitlementHandlers::class)->check($r));
            $handlers->bind('commerce.credit_accounts.resolve', fn ($r) => $this->app->make(Presentation\Internal\SchoolCreditReadHandlers::class)->resolve($r));
            $handlers->bind('commerce.ledger.read', fn ($r) => $this->app->make(Presentation\Internal\SchoolCreditReadHandlers::class)->read($r));
            $entries = config('commerce.wire.credentials');

            return new WireKernel(
                catalog: $catalog,
                owner: 'commerce',
                credentials: new CredentialStore('commerce', is_array($entries) ? $entries : [], $this->app->environment('production')),
                handlers: $handlers,
                registry: $this->app->make(IdempotencyRegistry::class),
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
    }

    private function registerBillium(): void
    {
        $bindings = config('edufy-billing-host.bindings');
        if ($bindings === null) {
            return;
        }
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
            ->give(fn () => $this->billingProfileOwnerClient(...));

        $this->app->scoped(HttpDocumentVaultClient::class, fn () => new HttpDocumentVaultClient(
            fn () => $this->ownerEndpoint('files'), new ContractCatalog($this->wireContractsDir()),
        ));
        $this->app->when(EdufyEdoDocumentDelivery::class)->needs(\Closure::class)
            ->give(fn () => fn () => $this->billingProfileOwnerClient('notifications'));

        $this->app->singleton(\Billium\Platform\Data\EventContracts\PublicEventDestinations::class,
            static fn () => \Billing\Infrastructure\Billium\Runtime\EdufyBilliumEventPublisher::destinations());

        // The pinned runner passes the authenticated namespace in its transaction-local
        // set_config batch. Derive the host routing key on that same connection before its first write.
        $this->app['events']->listen(QueryExecuted::class, static function (QueryExecuted $event): void {
            if ($event->connectionName !== config('billium.connection') || $event->connection->transactionLevel() === 0
                || !preg_match('/\ASELECT set_config\(\?, \?, true\)(?:, set_config\(\?, \?, true\))*\z/', $event->sql)) {
                return;
            }
            $settings = [];
            foreach (array_chunk($event->bindings, 2) as [$key, $value]) {
                $settings[$key] = $value;
            }
            if (!isset($settings['billium.installation_ref'], $settings['billium.environment'],
                $settings['billium.seller_ref'], $settings['billium.intent_owner_namespace'])) {
                return;
            }
            $scope = new RoutingScope($settings['billium.installation_ref'], $settings['billium.environment'],
                $settings['billium.seller_ref'], $settings['billium.intent_owner_namespace']);
            $event->connection->selectOne("SELECT set_config('billium.routing_scope_key', ?, true)", [$scope->key()], false);
        });

        foreach ([OutboxRelay::class, CommandOutboxRelay::class] as $relay) {
            $this->app->extend($relay, function ($original, $app) use ($relay) {
                $options = $app->make(BilliumOptions::class);
                $connection = $this->relayConnection($app['db']->connection($options->connection));
                return new $relay($connection, $app->make(EventPublisher::class), $options->outbox->claimSeconds,
                    $options->outbox->deliveryBackoffSeconds, $options->outbox->deliveryBudget);
            });
        }
    }

    /** The upstream relay claims inside a transaction and acknowledges in autocommit. Give
     * each database step its own seller scope while leaving the intervening publish at Tx0. */
    private function relayConnection(Connection $runtime): Connection
    {
        return new class($runtime, fn () => $this->app->make(CallerContext::class)->relayCaller()) extends Connection {
            public function __construct(private Connection $runtime, private \Closure $caller) {}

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

        return is_dir($candidate.'/_shared') ? $candidate : dirname(__DIR__, 4).'/contracts';
    }
}
