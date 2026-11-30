<?php

declare(strict_types=1);

namespace Marketplace;

use Billing\Application\Webhooks\WebhookProcessingObserver;
use Billing\Contracts\Segments\VerifiedAuthorPort;
use Commerz\Context\Contracts\ContextResolver;
use Commerz\Panels\Contracts\PanelPermissions;
use Commerz\Ports\Privacy\Contracts\PiiCipherPort;
use Edufy\Kernel\Attachments\AttachmentRegistrar;
use Edufy\Kernel\Lifecycle\LifecycleRegistrar;
use Edufy\Kernel\Lifecycle\PersonalDataSubjectResolvers;
use Edufy\Kernel\StateMachine\StateMachineRegistrar;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\OwnerEndpoint;
use Edufy\Wire\Client\WireClient;
use Edufy\Wire\Contracts\ContractCatalog;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\ServiceProvider;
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
use Marketplace\Contracts\LiveConferenceProvider;
use Marketplace\Contracts\MarketplaceSettlement;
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
use Marketplace\Infrastructure\Clients\Moderation\HttpListingReportStatus;
use Marketplace\Infrastructure\Clients\Moderation\HttpPrescreenPort;
use Marketplace\Infrastructure\Clients\Moderation\HttpTeachingSanctionLookup;
use Marketplace\Infrastructure\Commerz\EdufyCommerceContextResolver;
use Marketplace\Infrastructure\Commerz\EdufyPanelPermissions;
use Marketplace\Infrastructure\Commerz\EdufyPiiCipherAdapter;
use Marketplace\Infrastructure\Commerz\SchoolChannelIsolationGuard;
use Marketplace\Infrastructure\Commerz\SchoolPortalProvisioner;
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

// Contracts is the only public module surface. Neighbor modules depend on Contracts,
// not this module's Application. Operations are verb+object without an Action suffix; Services stay internal.
final class MarketplaceServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->scoped(ContextResolver::class, EdufyCommerceContextResolver::class);
        $this->app->scoped(PanelPermissions::class, EdufyPanelPermissions::class);
        $this->app->scoped(SchoolChannelIsolationGuard::class);
        $this->app->singleton(PiiCipherPort::class, static fn (): PiiCipherPort => new EdufyPiiCipherAdapter((string) config('app.key')));
        $this->app->scoped(SchoolPortalProvisioner::class);

        $this->app->scoped(VerifiedAuthorPort::class, BillingVerifiedAuthorAdapter::class);
        $this->registerUnavailableAdapters();
        $this->app->scoped(abstract: AuthorStanding::class, concrete: AuthorStandingReader::class);
        $this->app->scoped(abstract: MarketplaceSettlement::class, concrete: SettlementStatementReader::class);
        $this->app->scoped(abstract: RecordAuthorPayout::class, concrete: RecordAuthorPayoutAction::class);
        $this->app->scoped(abstract: LiveConferenceProvider::class, concrete: NullLiveConferenceProvider::class);
    }

    public function boot(): void
    {
        $this->callAfterResolving(Schedule::class, static function (Schedule $schedule): void {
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

        $this->app->make(WebhookProcessingObserver::class)->listen(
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
        $this->app->bind(DataLifecycleRegistry::class, LocalDataLifecycleRegistry::class);
        $this->app->bind(RetentionDays::class, SnapshotRetentionDays::class);
        $this->app->bind(StudentAgeReader::class, Infrastructure\Clients\Identity\HttpStudentAgeReader::class);
        $this->app->bind(CourseReader::class, LearningCourseReader::class);
        $this->app->bind(CourseCompleteness::class, fn ($app): CourseCompleteness => $app->make(CourseReader::class));
        $this->app->bind(AccountReader::class, Infrastructure\Clients\Identity\HttpAccountReader::class);
        $this->app->bind(CanonicalAccountResolver::class, Infrastructure\Clients\Identity\HttpCanonicalAccountResolver::class);
        $this->app->bind(PlatformModerationReader::class, Infrastructure\Clients\Identity\HttpPlatformModerationReader::class);
        $this->app->bind(ConsentService::class, Infrastructure\Clients\Identity\HttpConsentService::class);
        $this->app->bind(PrescreenPort::class, fn (): PrescreenPort => new HttpPrescreenPort($this->moderationClient(), $this->moderationContext()));
        $this->app->bind(ParentRelationshipReader::class, Infrastructure\Clients\Identity\HttpParentRelationshipReader::class);
        $this->app->bind(SettingsPort::class, PolicySnapshotSettings::class);
        $this->app->bind(ListingReportStatus::class, fn (): ListingReportStatus => new HttpListingReportStatus($this->moderationClient(), $this->moderationContext()));
        $this->app->bind(TeachingSanctionLookup::class, fn (): TeachingSanctionLookup => new HttpTeachingSanctionLookup($this->moderationClient(), $this->moderationContext()));
        $this->app->scoped(Infrastructure\Clients\Identity\IdentityPrincipals::class, fn (): Infrastructure\Clients\Identity\IdentityPrincipals => new Infrastructure\Clients\Identity\IdentityPrincipals($this->ownerClient('identity')));
        $this->app->bind(ErasureTombstones::class, IdentityErasureTombstones::class);
        $this->app->scoped(Contracts\Cutover\MarketplaceMoneyCutoverPort::class, Infrastructure\Billium\BilliumMarketplaceMoneyAdapter::class);
        $this->app->scoped(Application\Cutover\QualifyMarketplaceMoneyCutover::class, Application\Cutover\QualifyMarketplaceMoneyCutover::class);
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

        return dirname(__DIR__, 4).'/contracts';
    }
}
