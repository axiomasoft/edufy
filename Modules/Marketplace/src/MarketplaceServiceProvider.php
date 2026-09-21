<?php

declare(strict_types=1);

namespace Marketplace;

use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\ServiceProvider;
use Marketplace\Contracts\AuthorStanding;
use Marketplace\Domain\Market\Machines\AuthorVerificationMachine;
use Marketplace\Domain\Market\Machines\ListingMachine;
use Marketplace\Domain\Market\Machines\SubmissionMachine;
use Marketplace\Domain\Market\Models\MktAuthorLedgerEntry;
use Marketplace\Domain\Market\Models\MktAuthorProfile;
use Marketplace\Domain\Market\Models\MktListing;
use Marketplace\Domain\Market\Models\MktLiveSession;
use Marketplace\Domain\Market\Models\MktPurchase;
use Marketplace\Domain\Market\Models\MktSubmission;
use Marketplace\Infrastructure\Market\AuthorStandingReader;
use Platform\Contracts\StateMachinePort;

// Contracts is the only public module surface. Neighbor modules depend on Contracts,
// not this module's Application. Operations are verb+object without an Action suffix; Services stay internal.
final class MarketplaceServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->scoped(abstract: AuthorStanding::class, concrete: AuthorStandingReader::class);
    }

    public function boot(): void
    {
        $machines = $this->app->make(StateMachinePort::class);
        $machines->register(subjectType: 'mkt_author_profile', modelClass: MktAuthorProfile::class, edges: $this->app->make(AuthorVerificationMachine::class)->transitions());
        $machines->register(subjectType: 'mkt_submission', modelClass: MktSubmission::class, edges: $this->app->make(SubmissionMachine::class)->transitions());
        $machines->register(subjectType: 'mkt_listing', modelClass: MktListing::class, edges: $this->app->make(ListingMachine::class)->transitions());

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
}
