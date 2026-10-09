<?php

declare(strict_types=1);

namespace Marketplace;

use Billing\Application\Webhooks\WebhookProcessingObserver;
use Edufy\Kernel\Attachments\AttachmentRegistrar;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\ServiceProvider;
use Marketplace\Infrastructure\Composition\OwnerAdmission;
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
use Marketplace\Infrastructure\Files\LiveSessionRecordingVisibility;
use Marketplace\Infrastructure\Lifecycle\LiveSessionStudentSubjectResolver;
use Marketplace\Infrastructure\Live\NullLiveConferenceProvider;
use Marketplace\Infrastructure\Market\AuthorStandingReader;
use Marketplace\Infrastructure\Market\SettlementStatementReader;
use Edufy\Kernel\Lifecycle\LifecycleRegistrar;
use Edufy\Kernel\Lifecycle\PersonalDataSubjectResolvers;
use Edufy\Kernel\StateMachine\StateMachineRegistrar;

// Contracts is the only public module surface. Neighbor modules depend on Contracts,
// not this module's Application. Operations are verb+object without an Action suffix; Services stay internal.
final class MarketplaceServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->registerUnavailableAdapters();
        $this->app->scoped(abstract: AuthorStanding::class, concrete: AuthorStandingReader::class);
        $this->app->scoped(abstract: MarketplaceSettlement::class, concrete: SettlementStatementReader::class);
        $this->app->scoped(abstract: RecordAuthorPayout::class, concrete: RecordAuthorPayoutAction::class);
        $this->app->scoped(abstract: LiveConferenceProvider::class, concrete: NullLiveConferenceProvider::class);
    }

    public function boot(): void
    {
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

    /** A2.4: consumer ports of foreign capabilities -> named CapabilityUnavailable adapters (owner implementation pending). */
    private function registerUnavailableAdapters(): void
    {
        $this->app->bind(\Marketplace\Application\Ports\Platform\DataLifecycleRegistry::class, \Marketplace\Infrastructure\Unavailable\PlatformDataLifecycleRegistry::class);
        $this->app->bind(\Marketplace\Application\Ports\Platform\RetentionDays::class, \Marketplace\Infrastructure\Unavailable\PlatformRetentionDays::class);
        $this->app->bind(\Marketplace\Application\Ports\Identity\StudentAgeReader::class, \Marketplace\Infrastructure\Unavailable\IdentityStudentAgeReader::class);
        $this->app->bind(\Marketplace\Application\Ports\Identity\AccountReader::class, \Marketplace\Infrastructure\Unavailable\IdentityAccountReader::class);
        $this->app->bind(\Marketplace\Application\Ports\Identity\CanonicalAccountResolver::class, \Marketplace\Infrastructure\Unavailable\IdentityCanonicalAccountResolver::class);
        $this->app->bind(\Marketplace\Application\Ports\Identity\PlatformModerationReader::class, \Marketplace\Infrastructure\Unavailable\IdentityPlatformModerationReader::class);
        $this->app->bind(\Marketplace\Application\Ports\Identity\ConsentService::class, \Marketplace\Infrastructure\Unavailable\IdentityConsentService::class);
        $this->app->bind(\Marketplace\Application\Ports\School\PrescreenPort::class, \Marketplace\Infrastructure\Unavailable\SchoolPrescreenPort::class);
        $this->app->bind(\Marketplace\Application\Ports\Identity\ParentRelationshipReader::class, \Marketplace\Infrastructure\Unavailable\IdentityParentRelationshipReader::class);
        $this->app->bind(\Marketplace\Application\Ports\Platform\SettingsPort::class, \Marketplace\Infrastructure\Unavailable\PlatformSettingsPort::class);
        $this->app->bind(\Marketplace\Application\Ports\Notifications\CategoryRegistry::class, \Marketplace\Infrastructure\Unavailable\NotificationsCategoryRegistry::class);
        $this->app->bind(\Marketplace\Application\Ports\Moderation\ListingReportStatus::class, \Marketplace\Infrastructure\Unavailable\ModerationListingReportStatus::class);
        $this->app->bind(\Marketplace\Application\Ports\Moderation\TeachingSanctionLookup::class, \Marketplace\Infrastructure\Unavailable\ModerationTeachingSanctionLookup::class);
        $this->app->bind(\Marketplace\Application\Ports\Identity\ErasureTombstones::class, \Marketplace\Infrastructure\Unavailable\IdentityErasureTombstones::class);
        $this->app->bind(\Marketplace\Application\Ports\Platform\SettingsCatalogSync::class, \Marketplace\Infrastructure\Unavailable\PlatformSettingsCatalogSync::class);
    }
}
