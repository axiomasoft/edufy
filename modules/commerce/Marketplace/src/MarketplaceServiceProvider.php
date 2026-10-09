<?php

declare(strict_types=1);

namespace Marketplace;

use Billing\Application\Webhooks\WebhookProcessingObserver;
use Edufy\Kernel\Attachments\AttachmentRegistrar;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\ServiceProvider;
use App\Runtime\RuntimeSelection;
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

        if ($this->app->make(RuntimeSelection::class)->isProcess('http') && is_file($modulePath.'/routes.php')) {
            $this->loadRoutesFrom($modulePath.'/routes.php');
        }

        if ($this->app->make(RuntimeSelection::class)->isProcess('console') && is_dir($modulePath.'/database/migrations')) {
            $this->loadMigrationsFrom($modulePath.'/database/migrations');
        }
    }
}
