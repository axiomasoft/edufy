<?php

declare(strict_types=1);

namespace Analytics;

use Analytics\Application\Daily\SchoolAnalyticsJob;
use Analytics\Application\Digest\DigestSubscriber;
use Analytics\Application\Digest\ParentDigestProjector;
use Analytics\Application\Sources\AiCoreSource;
use Analytics\Application\Sources\BillingSource;
use Analytics\Application\Sources\JournalSource;
use Analytics\Application\Sources\ModerationSource;
use Analytics\Application\Sources\ShowcaseSource;
use Analytics\Domain\Models\ParentDigest;
use Analytics\Domain\Policies\ParentDigestPolicy;
use Analytics\Domain\Policies\SchoolAnalyticsPolicy;
use Analytics\Infrastructure\Erasure\ParentDigestErasureHandler;
use Analytics\Infrastructure\Lifecycle\ParentDigestRetentionPolicy;
use Analytics\Presentation\Console\BackfillCommand;
use Illuminate\Support\ServiceProvider;
use Edufy\Kernel\Lifecycle\LifecycleRegistrar;
use App\Runtime\RuntimeSelection;

final class AnalyticsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->scoped(ParentDigestProjector::class, ParentDigestProjector::class);
        $this->app->scoped(DigestSubscriber::class, DigestSubscriber::class);
        $this->app->scoped(SchoolAnalyticsJob::class, SchoolAnalyticsJob::class);
        $this->app->scoped(JournalSource::class, JournalSource::class);
        $this->app->scoped(ModerationSource::class, ModerationSource::class);
        $this->app->scoped(BillingSource::class, BillingSource::class);
        $this->app->scoped(ShowcaseSource::class, ShowcaseSource::class);
        $this->app->scoped(AiCoreSource::class, AiCoreSource::class);
        $this->app->scoped(ParentDigestPolicy::class, ParentDigestPolicy::class);
        $this->app->scoped(SchoolAnalyticsPolicy::class, SchoolAnalyticsPolicy::class);
    }

    public function boot(): void
    {
        $modulePath = dirname(__DIR__);

        $this->commands([BackfillCommand::class]);

        if (is_file($modulePath.'/routes.php')) {
            $this->loadRoutesFrom($modulePath.'/routes.php');
        }

        if ($this->app->make(RuntimeSelection::class)->isProcess('console') && is_dir($modulePath.'/database/migrations')) {
            $this->loadMigrationsFrom($modulePath.'/database/migrations');
        }

        $registry = $this->app->make(LifecycleRegistrar::class);
        $registry->register(model: ParentDigest::class, policy: ParentDigestRetentionPolicy::class);
        $registry->registerErasure(
            contour: 'jrn_parent_digest',
            handler: ParentDigestErasureHandler::class,
            models: [ParentDigest::class],
        );
    }
}
