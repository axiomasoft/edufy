<?php

declare(strict_types=1);

namespace Marketplace\Infrastructure\Providers;

use Billing\Contracts\Payments\BillingPaymentPort;
use Billing\Contracts\Payments\CheckoutPaymentRequest;
use Billing\Contracts\Segments\ActorSegment;
use Billing\Contracts\Segments\ActorSegmentRequest;
use Billing\Contracts\Segments\ActorSegmentResolver;
use Billing\Contracts\Segments\InsufficientSegmentEvidenceException;
use Billing\Contracts\Segments\ServiceContext;
use Billing\Contracts\Segments\VerifiedAuthorPort;
use Billing\Contracts\TariffCatalogPort;
use Billing\Contracts\WebhookProcessingObserverPort;
use Commerz\B2b\Quotes\Contracts\OrderPlacementPort;
use Commerz\Catalog\Variants\Internal\VariantSellables;
use Commerz\Context\CommerceContext;
use Commerz\Context\Contracts\ContextResolver;
use Commerz\Identity\CustomerRef;
use Commerz\Identity\IdempotencyKey;
use Commerz\Identity\SellableRef;
use Commerz\Links\Contracts\LinkRegistry;
use Commerz\Links\Data\LinkDefinition;
use Commerz\Links\Enums\CascadeUnlinkPolicy;
use Commerz\Links\Enums\LinkCardinality;
use Commerz\Operations\Contracts\OperationReceipts;
use Commerz\Operations\Fingerprint;
use Commerz\Outbox\Contracts\OutboxConsumer;
use Commerz\Panels\Contracts\PanelPermissions;
use Commerz\Plugins\CorePlugin;
use Commerz\Ports\Assets\Contracts\AssetResolverPort;
use Commerz\Ports\Privacy\Contracts\PiiCipherPort;
use Commerz\Ports\Sellables\Contracts\SellableProvider;
use Commerz\Ports\Sellables\Contracts\Sellables;
use Commerz\Quotes\Data\QuotedLine;
use Commerz\Quotes\Data\TaxLine;
use Commerz\Sales\Carts\Contracts\Carts;
use Commerz\Sales\Carts\Data\CartId;
use Commerz\Sales\Checkout\Contracts\Checkout;
use Commerz\Sales\Checkout\Contracts\OrderSplitterPort;
use Commerz\Sales\Common\Data\LineQuantity;
use Commerz\Sales\Fulfillments\Contracts\FulfillmentOrders;
use Commerz\Sales\Fulfillments\Data\CreateFulfillmentOrder;
use Commerz\Sales\Gateways\Contracts\PaymentGateway;
use Commerz\Sales\Orders\Contracts\Orders;
use Commerz\Sales\Orders\Data\DraftLine;
use Commerz\Sales\Orders\Data\DraftOrder;
use Commerz\Sales\Orders\Data\OrderId;
use Commerz\Sales\Orders\Data\OrderLineId;
use Commerz\Sales\Payments\Contracts\Payments;
use Commerz\Sales\Refunds\Contracts\Refunds;
use Commerz\Stores\Contracts\Channels;
use Commerz\Stores\Data\ChannelId;
use Commerz\Subscriptions\Billing\Contracts\BillingSchedule;
use Commerz\Subscriptions\Renewals\Contracts\RenewalOrderCreator;
use Edufy\Kernel\Attachments\AttachmentRegistrar;
use Edufy\Kernel\Events\DomainEvent;
use Edufy\Kernel\Events\EventRegistry;
use Edufy\Kernel\Lifecycle\LifecycleRegistrar;
use Edufy\Kernel\Lifecycle\PersonalDataSubjectResolvers;
use Edufy\Kernel\StateMachine\StateMachineRegistrar;
use Edufy\Kernel\Tenancy\TenantSqlOwnerExemptions;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\OwnerEndpoint;
use Edufy\Wire\Client\PrincipalClient;
use Edufy\Wire\Client\WireClient;
use Edufy\Wire\Contracts\ContractCatalog;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\ServiceProvider;
use LogicException;
use Marketplace\Application\Crm\CreateDraftOrderFromEnrollment;
use Marketplace\Application\Crm\EnrollmentActivatedConsumer;
use Marketplace\Application\Cutover\QualifyMarketplaceMoneyCutover;
use Marketplace\Application\Ports\Billing\CrmInvoicePort;
use Marketplace\Application\Ports\Identity\AccountReader;
use Marketplace\Application\Ports\Identity\CanonicalAccountResolver;
use Marketplace\Application\Ports\Identity\ConsentService;
use Marketplace\Application\Ports\Identity\ErasureTombstones;
use Marketplace\Application\Ports\Identity\ParentRelationshipReader;
use Marketplace\Application\Ports\Identity\PlatformModerationReader;
use Marketplace\Application\Ports\Identity\StudentAgeReader;
use Marketplace\Application\Ports\Learning\CourseReader;
use Marketplace\Application\Ports\Moderation\ListingReportStatus;
use Marketplace\Application\Ports\Moderation\PrescreenPort;
use Marketplace\Application\Ports\Moderation\TeachingSanctionLookup;
use Marketplace\Application\Ports\Platform\DataLifecycleRegistry;
use Marketplace\Application\Ports\Platform\RetentionDays;
use Marketplace\Application\Ports\Platform\SettingsPort;
use Marketplace\Contracts\AuthorStanding;
use Marketplace\Contracts\Cutover\MarketplaceMoneyCutoverPort;
use Marketplace\Contracts\LiveConferenceProvider;
use Marketplace\Contracts\MarketplaceSettlement;
use Marketplace\Contracts\Purchase\PurchaseAdmissionPort;
use Marketplace\Contracts\Purchase\PurchaseAdmissionRequest;
use Marketplace\Contracts\RecordAuthorPayout;
use Marketplace\Domain\Lifecycle\AuthorProfileLifecycleHandler;
use Marketplace\Domain\Lifecycle\LedgerRetentionVerdict;
use Marketplace\Domain\Lifecycle\LiveRecordingLifecycleHandler;
use Marketplace\Domain\Lifecycle\PurchaseLifecycleHandler;
use Marketplace\Domain\Market\Actions\ConfirmPurchasePayment;
use Marketplace\Domain\Market\Actions\RecordAuthorPayout as RecordAuthorPayoutAction;
use Marketplace\Domain\Market\Machines\AuthorVerificationMachine;
use Marketplace\Domain\Market\Machines\ListingMachine;
use Marketplace\Domain\Market\Machines\PurchaseMachine;
use Marketplace\Domain\Market\Machines\SubmissionMachine;
use Marketplace\Domain\Market\Models\MktAuthorLedgerEntry;
use Marketplace\Domain\Market\Models\MktAuthorProfile;
use Marketplace\Domain\Market\Models\MktListing;
use Marketplace\Domain\Market\Models\MktLiveSession;
use Marketplace\Domain\Market\Models\MktPurchase;
use Marketplace\Domain\Market\Models\MktSubmission;
use Marketplace\Domain\Market\Services\CourseCompleteness;
use Marketplace\Domain\Market\Services\LivePurchaseConsentGate;
use Marketplace\Domain\Market\Services\PurchaseAdmissionService;
use Marketplace\Domain\Market\Services\PurchaseGuard;
use Marketplace\Domain\Models\SchoolPortal;
use Marketplace\Infrastructure\Billium\BilliumMarketplaceMoneyAdapter;
use Marketplace\Infrastructure\Clients\Identity\HttpAccountReader;
use Marketplace\Infrastructure\Clients\Identity\HttpCanonicalAccountResolver;
use Marketplace\Infrastructure\Clients\Identity\HttpConsentService;
use Marketplace\Infrastructure\Clients\Identity\HttpParentRelationshipReader;
use Marketplace\Infrastructure\Clients\Identity\HttpPlatformModerationReader;
use Marketplace\Infrastructure\Clients\Identity\HttpStudentAgeReader;
use Marketplace\Infrastructure\Clients\Identity\IdentityPrincipals;
use Marketplace\Infrastructure\Clients\Moderation\HttpListingReportStatus;
use Marketplace\Infrastructure\Clients\Moderation\HttpPrescreenPort;
use Marketplace\Infrastructure\Clients\Moderation\HttpTeachingSanctionLookup;
use Marketplace\Infrastructure\Commerz\Assets\VaulterAssetResolver;
use Marketplace\Infrastructure\Commerz\B2b\B2bHierarchySyncService;
use Marketplace\Infrastructure\Commerz\B2b\EdufyB2bOrderPlacement;
use Marketplace\Infrastructure\Commerz\Checkout\EdufySellerOrderSplitter;
use Marketplace\Infrastructure\Commerz\Checkout\PurchaseAdmissionPreCommitGuard;
use Marketplace\Infrastructure\Commerz\EdufyCommerceContextResolver;
use Marketplace\Infrastructure\Commerz\EdufyPanelPermissions;
use Marketplace\Infrastructure\Commerz\EdufyPiiCipherAdapter;
use Marketplace\Infrastructure\Commerz\Fulfillment\PhysicalShipmentDispatchReceipt;
use Marketplace\Infrastructure\Commerz\Fulfillment\PhysicalShipmentFulfillmentPort;
use Marketplace\Infrastructure\Commerz\Gateways\BilliumB2bInvoiceGateway;
use Marketplace\Infrastructure\Commerz\Gateways\BilliumPaymentGateway;
use Marketplace\Infrastructure\Commerz\Outbox\BilliumPaymentOutcomeToCommerzBridge;
use Marketplace\Infrastructure\Commerz\Outbox\EdufyCommerceOutboxConsumer;
use Marketplace\Infrastructure\Commerz\Refunds\DatabasePaymentOrderTargetResolver;
use Marketplace\Infrastructure\Commerz\Refunds\PaymentOrderTargetResolver;
use Marketplace\Infrastructure\Commerz\SchoolChannelIsolationGuard;
use Marketplace\Infrastructure\Commerz\SchoolPortalChannelOwner;
use Marketplace\Infrastructure\Commerz\SchoolPortalProvisioner;
use Marketplace\Infrastructure\Commerz\Sellables\AiCreditPackSellableProvider;
use Marketplace\Infrastructure\Commerz\Sellables\EdufyMarketplaceSellableProvider;
use Marketplace\Infrastructure\Commerz\Sellables\TariffPlanSellableProvider;
use Marketplace\Infrastructure\Commerz\Sellables\TutorPackageSellableProvider;
use Marketplace\Infrastructure\Commerz\Subscriptions\EdufyRenewalOrderCreator;
use Marketplace\Infrastructure\Commerz\Subscriptions\RenewalConsent;
use Marketplace\Infrastructure\Composition\OwnerAdmission;
use Marketplace\Infrastructure\Files\LiveSessionRecordingVisibility;
use Marketplace\Infrastructure\Lifecycle\LiveSessionStudentSubjectResolver;
use Marketplace\Infrastructure\Lifecycle\LocalDataLifecycleRegistry;
use Marketplace\Infrastructure\Live\NullLiveConferenceProvider;
use Marketplace\Infrastructure\Market\AuthorStandingReader;
use Marketplace\Infrastructure\Market\BillingVerifiedAuthorAdapter;
use Marketplace\Infrastructure\Market\SettlementStatementReader;
use Marketplace\Infrastructure\Settings\PolicySnapshotSettings;
use Marketplace\Infrastructure\Settings\SnapshotRetentionDays;
use Marketplace\Infrastructure\Unavailable\IdentityErasureTombstones;
use Marketplace\Infrastructure\Unavailable\LearningCourseReader;
use Marketplace\Presentation\Internal\B2bQuotesHandlers;
use Marketplace\Presentation\Internal\StorefrontHandlers;
use Packman\Plugins\Contracts\Registry\ExtensionPlugin;
use Packman\Plugins\Data\Plugin\PluginManifest;
use Packman\Plugins\Laravel\ExtensionRegistrar;
use Packman\Plugins\Laravel\PluginRegistrar;

// Contracts is the only public module surface. Neighbor modules depend on Contracts,
// not this module's Application. Operations are verb+object without an Action suffix; Services stay internal.
abstract class MarketplaceServiceProviderRegistration extends ServiceProvider
{
    public function register(): void
    {
        $this->registerCrmEvent();
        $this->registerCrmInvoice();
        $this->app->scoped(ContextResolver::class, EdufyCommerceContextResolver::class);
        $this->app->scoped(PanelPermissions::class, EdufyPanelPermissions::class);
        $this->app->scoped(SchoolChannelIsolationGuard::class);
        $this->app->singleton(PiiCipherPort::class, static fn (): PiiCipherPort => new EdufyPiiCipherAdapter((string) config('app.key')));
        $this->app->scoped(SchoolPortalProvisioner::class);

        $this->registerCommerceAdapters();
        $this->app->scoped(VerifiedAuthorPort::class, BillingVerifiedAuthorAdapter::class);
        $this->registerUnavailableAdapters();
        $this->app->scoped(abstract: AuthorStanding::class, concrete: AuthorStandingReader::class);
        $this->app->scoped(abstract: MarketplaceSettlement::class, concrete: SettlementStatementReader::class);
        $this->app->scoped(abstract: RecordAuthorPayout::class, concrete: RecordAuthorPayoutAction::class);
        $this->app->scoped(abstract: LiveConferenceProvider::class, concrete: NullLiveConferenceProvider::class);
    }

    private function registerCrmEvent(): void
    {
        // The v1 event schema owns the payload. This supplies carrier routing metadata.
        $definition = [
            'name' => EnrollmentActivatedConsumer::EVENT, 'schema_version' => 1, 'owner_module' => 'Showcase',
            'class' => DomainEvent::class, 'payload_fields' => [], 'emitters' => [],
            'subscribers' => [EnrollmentActivatedConsumer::CONSUMER_KEY],
            'cancellable' => false, 'status' => 'active', 'deprecated_since' => null, 'replaced_by' => null,
            'scope' => 'school',
        ];
        $this->app->extend(EventRegistry::class, fn (EventRegistry $base): EventRegistry => new readonly class($base, $definition, $this->app) implements EventRegistry
        {
            public function __construct(private EventRegistry $base, private array $definition, private Container $container) {}

            public function all(): array
            {
                return [...$this->base->all(), $this->definition];
            }

            public function definition(string $name, int $version): array
            {
                return $name === EnrollmentActivatedConsumer::EVENT && $version === 1
                    ? $this->definition
                    : $this->base->definition($name, $version);
            }

            public function validate(DomainEvent $event): array
            {
                return $this->base->validate($event);
            }

            public function subscriber(string $consumerKey): callable
            {
                return $consumerKey === EnrollmentActivatedConsumer::CONSUMER_KEY
                    ? [$this->container->make(EnrollmentActivatedConsumer::class), 'handle']
                    : $this->base->subscriber($consumerKey);
            }
        });
    }

    private function registerCrmInvoice(): void
    {
        $this->app->scoped(CrmInvoicePort::class, static fn ($app): CrmInvoicePort => new readonly class($app->make(Orders::class), $app->make(Carts::class), $app->make(Channels::class), $app->make(OperationReceipts::class), $app->make(LinkRegistry::class), $app->make(BillingPaymentPort::class)) implements CrmInvoicePort
        {
            private const string DRAFT_OPERATION = 'edufy.crm_enrollment_draft';

            public function __construct(
                private Orders $orders,
                private Carts $carts,
                private Channels $channels,
                private OperationReceipts $receipts,
                private LinkRegistry $links,
                private BillingPaymentPort $payments,
            ) {
                if (! $this->links->hasDefinition(self::DRAFT_OPERATION)) {
                    $this->links->define(new LinkDefinition(self::DRAFT_OPERATION, 'enrollment_order_operation', 'cart',
                        LinkCardinality::OneToOne, CascadeUnlinkPolicy::Restrict));
                }
            }

            public function createDraft(string $schoolId, string $paidServiceRef, string $operationId): string
            {
                $fingerprint = Fingerprint::of(['school_id' => $schoolId, 'paid_service_ref' => $paidServiceRef]);

                return $this->receipts->once(
                    self::DRAFT_OPERATION,
                    IdempotencyKey::of($operationId),
                    $fingerprint,
                    function () use ($schoolId, $paidServiceRef, $operationId, $fingerprint): string {
                        // The link outlives Commerz's prunable operation receipt and commits with the draft.
                        $retained = $this->links->linksForMany(self::DRAFT_OPERATION, [$operationId])[$operationId][0] ?? null;
                        if ($retained !== null) {
                            if (($retained->extra['fingerprint'] ?? null) !== $fingerprint) {
                                throw new LogicException('Enrollment draft input conflicts with the retained Commerz operation.');
                            }

                            return $retained->rightId;
                        }
                        $id = $this->createSchoolDraft($schoolId, $paidServiceRef);
                        $this->links->link(self::DRAFT_OPERATION, $operationId, $id, extra: ['fingerprint' => $fingerprint]);

                        return $id;
                    },
                    static fn (string $id): array => ['cart_id' => $id],
                    static fn (array $receipt): string => $receipt['cart_id'],
                );
            }

            private function createSchoolDraft(string $schoolId, string $paidServiceRef): string
            {
                $portal = SchoolPortal::query()->whereKey($schoolId)->where('status', 'active')->sole();
                $channel = $this->channels->assertActive(new ChannelId($portal->channel_id));
                if ($channel->store->value !== $portal->store_id) {
                    throw new \DomainException('The enrollment draft must use the active store of its school.');
                }
                $context = CommerceContext::for($channel->id, $channel->defaultCurrency, $channel->defaultLocale)
                    ->withCustomer(CustomerRef::of('school', $schoolId));

                return $this->orders->draft(new DraftOrder($context, [
                    new DraftLine(SellableRef::fromString($paidServiceRef), 1),
                ]))->id->value;
            }

            public function quoteDraft(string $draftId): array
            {
                $quote = $this->carts->quote(new CartId($draftId));
                if ($quote->rejections !== [] || $quote->delivery !== null || $quote->total->amountMinor < 1) {
                    throw new \DomainException('The enrollment draft must be a payable service quote.');
                }

                return [
                    'amountMinor' => $quote->total->amountMinor,
                    'currency' => $quote->total->currency->code,
                    'taxMinor' => $quote->totals->taxTotal->amountMinor,
                    'lines' => array_map(static fn (QuotedLine $line): array => [
                        'id' => $line->lineId,
                        'component' => (string) $line->sellable->ref,
                        'name' => $line->sellable->name,
                        'quantity' => $line->quantity,
                        'total' => $line->total->amountMinor,
                        'tax' => array_sum(array_map(static fn (TaxLine $tax): int => $tax->amount->amountMinor, $line->taxLines)),
                    ], $quote->lines),
                ];
            }

            public function issue(CheckoutPaymentRequest $request): string
            {
                return $this->payments->issueB2bInvoice($request)->billiumOperationRef;
            }
        });
    }

    private function registerCommerceAdapters(): void
    {
        // Packman reads keys before Billium boots. Resolve the configured ports on first use.
        foreach ([
            BilliumPaymentGateway::class,
            BilliumB2bInvoiceGateway::class,
            EdufyCommerceOutboxConsumer::class,
        ] as $contribution) {
            $this->app->bind($contribution, static fn ($app) => (new \ReflectionClass($contribution))
                ->newLazyProxy(static fn () => $app->build($contribution)));
        }
        $this->app->scoped(PaymentOrderTargetResolver::class,
            DatabasePaymentOrderTargetResolver::class);
        $this->app->singleton(OrderSplitterPort::class, EdufySellerOrderSplitter::class);
        $this->app->bind(OrderPlacementPort::class, EdufyB2bOrderPlacement::class);
        $this->app->singleton(RenewalConsent::class);
        $this->app->scoped(EdufyRenewalOrderCreator::class);
        $this->app->alias(EdufyRenewalOrderCreator::class, RenewalOrderCreator::class);
        $this->app->extend(BillingSchedule::class,
            static fn ($schedule, $app) => $app->make(EdufyRenewalOrderCreator::class));
        $this->app->singleton(StorefrontHandlers::class, fn () => new StorefrontHandlers(
            fn () => new PrincipalClient($this->ownerClient('identity'))));
        $this->app->scoped(B2bQuotesHandlers::class);
        $this->app->tag([StorefrontHandlers::class, B2bQuotesHandlers::class], 'commerce.wire.handlers');
        $this->app->extend(Sellables::class,
            static fn ($inner) => EdufySellerOrderSplitter::withFrozenPackTerms($inner));
        $this->app->extend(VariantSellables::class,
            static fn ($variants) => EdufySellerOrderSplitter::withVariantSellers($variants));
        $this->app->bind(PhysicalShipmentFulfillmentPort::class,
            static fn () => new class implements PhysicalShipmentFulfillmentPort
            {
                public function enqueueShipment(string $effectKey, string $orderId, string $lineId, int $quantity): PhysicalShipmentDispatchReceipt
                {
                    $dispatch = app(FulfillmentOrders::class)->create(new CreateFulfillmentOrder(
                        new OrderId($orderId), config('commerce.shipment_location', 'default'),
                        [new LineQuantity(new OrderLineId($lineId), $quantity)],
                        idempotencyKey: new IdempotencyKey($effectKey)));

                    return new PhysicalShipmentDispatchReceipt($dispatch->id->value);
                }
            });
        ExtensionRegistrar::builtInFor($this->app, EdufySellablesPlugin::class);
        $this->app->bind(AiCreditPackSellableProvider::class, static fn ($app): AiCreditPackSellableProvider => new AiCreditPackSellableProvider(
            $app->make(PurchaseAdmissionPort::class),
            static function (CommerceContext $context) use ($app): ?string {
                $school = $app->make(SchoolPortalProvisioner::class)->currentSchoolId();

                return $school !== null && SchoolPortal::query()->whereKey($school)
                    ->where(['channel_id' => $context->channel->value, 'status' => 'active'])->exists() ? $school : null;
            },
        ));
        $this->app->bind(TariffPlanSellableProvider::class, static fn ($app): TariffPlanSellableProvider => new TariffPlanSellableProvider(
            $app->make(TariffCatalogPort::class),
        ));
        $this->app->scoped(PurchaseGuard::class);
        $this->app->scoped(PurchaseAdmissionPort::class, static fn ($app) => StorefrontHandlers::admissionPort(
            $app->make(PurchaseAdmissionService::class)));
        $this->app->bind(PurchaseAdmissionService::class, fn ($app): PurchaseAdmissionService => new PurchaseAdmissionService(
            isBuyerAdult: fn (string $buyer): bool => $app->make(PurchaseGuard::class)->isBuyerAdult($buyer),
            ageYears: fn (string $student): ?int => $app->make(StudentAgeReader::class)->ageYears($student),
            linksParentToStudent: function (string $buyer, string $student) use ($app): bool {
                $reader = $app->make(ParentRelationshipReader::class);
                if ($reader instanceof HttpParentRelationshipReader) {
                    $reader = new HttpParentRelationshipReader(new IdentityPrincipals($this->ownerClient('identity')));
                }

                return $app->make(PurchaseGuard::class)->buyerLinkedToStudent($buyer, $student, $reader);
            },
            consent: function () use ($app): LivePurchaseConsentGate {
                $reader = $app->make(ConsentService::class);
                if ($reader instanceof HttpConsentService) {
                    // A grant observed while quoting a cart must never authorize a later checkout.
                    return new LivePurchaseConsentGate(new HttpConsentService(new IdentityPrincipals($this->ownerClient('identity'))));
                }

                return new LivePurchaseConsentGate($reader);
            },
            eligibleForPack: $this->eligibleForPack(...),
        ));
        $this->app->extend(Checkout::class, static fn (Checkout $checkout, $app): PurchaseAdmissionPreCommitGuard => new PurchaseAdmissionPreCommitGuard(
            $checkout, $app->make(Carts::class), $app->make(PurchaseAdmissionPort::class),
        ));
        $this->app->scoped(B2bHierarchySyncService::class);
        $this->app->scoped(VaulterAssetResolver::class, fn (): VaulterAssetResolver => new VaulterAssetResolver(
            $this->ownerClient('files'), $this->assetStorefront(...),
        ));
        $this->app->scoped(AssetResolverPort::class, VaulterAssetResolver::class);
    }

    private function eligibleForPack(PurchaseAdmissionRequest $request): bool
    {
        $context = match ($request->targetSegment) {
            'parent_family', 'school_topup' => ServiceContext::PortalCommerce,
            'tutor' => ServiceContext::TutorWorkspace,
            default => null,
        };
        if ($request->buyerId === null || $context === null
            || ($request->targetSegment === 'school_topup' && $request->schoolId === null)) {
            return false;
        }

        try {
            $segment = $this->app->make(ActorSegmentResolver::class)->resolve(new ActorSegmentRequest(
                $request->buyerId, $context,
                schoolId: $request->targetSegment === 'school_topup' ? $request->schoolId : null,
                studentId: $request->studentId,
            ))->segment;
        } catch (InsufficientSegmentEvidenceException) {
            return false;
        }

        return match ($request->targetSegment) {
            'parent_family' => $segment === ActorSegment::Parent,
            'school_topup' => in_array($segment, [ActorSegment::PublicSchool, ActorSegment::PrivateSchool], true),
            'tutor' => in_array($segment, [ActorSegment::SchoolTutor, ActorSegment::PrivateTutor], true),
            default => false,
        };
    }

    /** @return ?array{store_id: string, channel_id: string, scope_type: string, scope_id: ?string, credential: string} */
    private function assetStorefront(): ?array
    {
        $credential = $this->app->make('request')->headers->get('X-Actor-Credential');
        if ($credential === null || $credential === '') {
            return null;
        }

        $school = $this->app->make(SchoolPortalProvisioner::class)->currentSchoolId();
        $channelId = $this->app->make(ContextResolver::class)->resolve()->channel;
        $channel = $this->app->make(Channels::class)->assertActive($channelId);

        return [
            'store_id' => $channel->store->value,
            'channel_id' => $channelId->value,
            'scope_type' => $school === null ? 'platform' : 'school',
            'scope_id' => $school,
            'credential' => $credential,
        ];
    }

    public function boot(): void
    {
        $this->app->make(TenantSqlOwnerExemptions::class)
            ->register(new SchoolPortalChannelOwner);
        $this->callAfterResolving(Schedule::class, static function (Schedule $schedule): void {
            $schedule->command('edufy:outbox:sweep')->everyMinute()->withoutOverlapping();
            $schedule->call(static fn () => app(CreateDraftOrderFromEnrollment::class)->resumePending())
                ->name('commerce:resume-crm-enrollment-orders')->everyMinute()->withoutOverlapping();
        });
        $this->callAfterResolving(Schedule::class, static function (Schedule $schedule): void {
            $schedule->call(static fn () => app(BilliumPaymentOutcomeToCommerzBridge::class)
                ->reconcilePending(app(Payments::class)))
                ->name('commerce.billium.reconcile')->everyMinute()->withoutOverlapping();
            $schedule->call(static fn () => app(BilliumPaymentOutcomeToCommerzBridge::class)
                ->reconcileRefunds(app(Refunds::class)))
                ->name('commerce.billium.reconcile-refunds')->everyMinute()->withoutOverlapping();
            $schedule->command('commerz:outbox:relay')->everyMinute()->withoutOverlapping();
            $schedule->command('commerz:sales:expire-orders')->everyMinute()->withoutOverlapping();
            $schedule->command('commerz:subscriptions:bill')->everyMinute()->withoutOverlapping();
        });

        $machines = $this->app->make(StateMachineRegistrar::class);
        $purchaseMachine = $this->app->make(PurchaseMachine::class);
        $machines->register(subjectType: 'mkt_author_profile', modelClass: MktAuthorProfile::class, edges: $this->app->make(AuthorVerificationMachine::class)->transitions());
        $machines->register(subjectType: 'mkt_submission', modelClass: MktSubmission::class, edges: $this->app->make(SubmissionMachine::class)->transitions());
        $machines->register(subjectType: 'mkt_listing', modelClass: MktListing::class, edges: $this->app->make(ListingMachine::class)->transitions());
        $machines->registerCreation(subjectType: 'mkt_purchase', edge: 'course.purchase', transitionFactory: fn () => $purchaseMachine->creation());
        $machines->register(subjectType: 'mkt_purchase', modelClass: MktPurchase::class, edges: $purchaseMachine->transitions());

        $this->app->make(WebhookProcessingObserverPort::class)->listen(
            step: 'payment',
            listener: function (): void {
                $paymentId = app()->bound('billing.webhook.current_payment_id')
                    ? app('billing.webhook.current_payment_id')
                    : null;
                if (! is_string($paymentId) || $paymentId === '') {
                    return;
                }

                $this->app->make(ConfirmPurchasePayment::class)->handleByPaymentId(paymentId: $paymentId);
            },
        );

        $this->app->make(AttachmentRegistrar::class)->register(
            attachableType: MktLiveSession::class,
            visibility: function () {
                OwnerAdmission::require('commerce.files.live_recording_visibility');

                return $this->app->make(LiveSessionRecordingVisibility::class);
            },
        );

        $lifecycle = $this->app->make(LifecycleRegistrar::class);
        AuthorProfileLifecycleHandler::register(registry: $lifecycle);
        LiveRecordingLifecycleHandler::register(registry: $lifecycle);
        PurchaseLifecycleHandler::register(registry: $lifecycle);
        LedgerRetentionVerdict::register(registry: $lifecycle);

        $this->app->make(PersonalDataSubjectResolvers::class)->register(new LiveSessionStudentSubjectResolver);

        Relation::morphMap([
            'mkt_author_profiles' => MktAuthorProfile::class,
            'mkt_listings' => MktListing::class,
            'mkt_submissions' => MktSubmission::class,
            'mkt_purchases' => MktPurchase::class,
            'mkt_live_sessions' => MktLiveSession::class,
            'mkt_author_ledger' => MktAuthorLedgerEntry::class,
        ]);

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
        $this->app->bind(DataLifecycleRegistry::class, LocalDataLifecycleRegistry::class);
        $this->app->bind(RetentionDays::class, SnapshotRetentionDays::class);
        $this->app->bind(StudentAgeReader::class, HttpStudentAgeReader::class);
        $this->app->bind(CourseReader::class, LearningCourseReader::class);
        $this->app->bind(CourseCompleteness::class, fn ($app): CourseCompleteness => $app->make(CourseReader::class));
        $this->app->bind(AccountReader::class, HttpAccountReader::class);
        $this->app->bind(CanonicalAccountResolver::class, HttpCanonicalAccountResolver::class);
        $this->app->bind(PlatformModerationReader::class, HttpPlatformModerationReader::class);
        $this->app->bind(ConsentService::class, HttpConsentService::class);
        $this->app->bind(PrescreenPort::class, fn (): PrescreenPort => new HttpPrescreenPort($this->moderationClient(), $this->moderationContext()));
        $this->app->bind(ParentRelationshipReader::class, HttpParentRelationshipReader::class);
        $this->app->bind(SettingsPort::class, PolicySnapshotSettings::class);
        $this->app->bind(ListingReportStatus::class, fn (): ListingReportStatus => new HttpListingReportStatus($this->moderationClient(), $this->moderationContext()));
        $this->app->bind(TeachingSanctionLookup::class, fn (): TeachingSanctionLookup => new HttpTeachingSanctionLookup($this->moderationClient(), $this->moderationContext()));
        $this->app->scoped(IdentityPrincipals::class, fn (): IdentityPrincipals => new IdentityPrincipals($this->ownerClient('identity')));
        $this->app->bind(ErasureTombstones::class, IdentityErasureTombstones::class);
        $this->app->scoped(MarketplaceMoneyCutoverPort::class, BilliumMarketplaceMoneyAdapter::class);
        $this->app->scoped(QualifyMarketplaceMoneyCutover::class, QualifyMarketplaceMoneyCutover::class);
    }

    /** wire client of the moderation owner (COMMERCE_MODERATION_URL/_CREDENTIAL); an unset endpoint fails closed. */
    private function moderationClient(): WireClient
    {
        return $this->ownerClient('moderation');
    }

    /** wire client of an owner (COMMERCE_<OWNER>_URL/_CREDENTIAL); an unset endpoint fails closed outside testing. */
    private function ownerClient(string $owner): WireClient
    {
        $secret = getenv('COMMERCE_'.strtoupper($owner).'_CREDENTIAL');
        $url = getenv('COMMERCE_'.strtoupper($owner).'_URL');
        $testing = ! $this->app->environment('production');
        if (! is_string($url) || $url === '' || ! is_string($secret) || strlen($secret) < 32) {
            if (! $testing) {
                throw new CapabilityUnavailable('commerce.'.$owner, $owner, 'wire:unavailable:not_applied');
            }
            $url = 'http://127.0.0.1:9';
            $secret = str_repeat('a', 32);
        }

        return new WireClient(
            new ContractCatalog($this->moderationContractsDir()),
            new OwnerEndpoint('commerce', $owner, $url, $secret, $testing),
        );
    }

    /** @return \Closure(string, ?string): CallContext school scope of the object, platform scope without a school */
    private function moderationContext(): \Closure
    {
        return static fn (string $purpose, ?string $schoolId): CallContext => new CallContext(
            operationId: CallContext::uuid(),
            correlationId: CallContext::uuid(),
            scope: ['type' => $schoolId === null ? 'platform' : 'school', 'owner' => 'moderation', 'id' => $schoolId, 'purpose' => $purpose],
        );
    }

    private function moderationContractsDir(): string
    {
        $fromEnv = getenv('EDUFY_WIRE_CONTRACTS');
        if (is_string($fromEnv) && is_dir($fromEnv.'/_shared')) {
            return $fromEnv;
        }
        $candidate = dirname(base_path(), 2).'/contracts';
        if (is_dir($candidate.'/_shared')) {
            return $candidate;
        }

        return dirname(__DIR__, 6).'/contracts';
    }
}

// Packman discovers this host contribution through the Marketplace service provider.
final class EdufySellablesPlugin implements ExtensionPlugin
{
    public function manifest(): PluginManifest
    {
        return new PluginManifest(id: 'edufy.marketplace', version: '0.1.0', requires: [CorePlugin::ID, 'commerz.sales']);
    }

    public function register(PluginRegistrar $registrar): void
    {
        $registrar->contribute(PaymentGateway::KIND, BilliumPaymentGateway::class);
        $registrar->contribute(PaymentGateway::KIND, BilliumB2bInvoiceGateway::class);
        $registrar->contribute(OutboxConsumer::KIND, EdufyCommerceOutboxConsumer::class);
        foreach ([
            AiCreditPackSellableProvider::class,
            EdufyMarketplaceSellableProvider::class,
            TariffPlanSellableProvider::class,
            TutorPackageSellableProvider::class,
        ] as $provider) {
            $registrar->contribute(SellableProvider::KIND, $provider);
        }
    }
}
