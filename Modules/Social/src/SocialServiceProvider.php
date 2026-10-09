<?php

declare(strict_types=1);

namespace Social;

use Illuminate\Support\ServiceProvider;
use App\Runtime\RuntimeSelection;
use Social\Infrastructure\Composition\OwnerAdmission;
use Edufy\Kernel\Lifecycle\LifecycleRegistrar;
use Social\Domain\Models\Poll;
use Social\Domain\Models\PollVote;
use Social\Domain\Models\PostMeta;
use Social\Domain\Models\PostPromotion;
use Social\Infrastructure\Erasure\SocialErasureHandler;
use Social\Infrastructure\Lifecycle\PollRetentionPolicy;
use Social\Infrastructure\Lifecycle\PollVoteRetentionPolicy;
use Social\Infrastructure\Lifecycle\PostMetaRetentionPolicy;
use Social\Infrastructure\Lifecycle\PostPromotionRetentionPolicy;
use Social\Infrastructure\SocialServiceBindings;

// Contracts is the only public module surface. Neighbor modules depend on Contracts,
// not this module's Application. Operations are verb+object without an Action suffix; Services stay internal.
final class SocialServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $modulePath = dirname(__DIR__);
        $this->mergeConfigFrom(path: $modulePath.'/config/social.php', key: 'social');

        SocialServiceBindings::register(app: $this->app);
    }

    public function boot(): void
    {
        $modulePath = dirname(__DIR__);

        if ($this->app->make(RuntimeSelection::class)->isProcess('http') && is_file($modulePath.'/routes.php')) {
            $this->loadRoutesFrom($modulePath.'/routes.php');
        }

        if ($this->app->make(RuntimeSelection::class)->isProcess('console') && is_dir($modulePath.'/database/migrations')) {
            $this->loadMigrationsFrom($modulePath.'/database/migrations');
        }

        $registry = $this->app->make(LifecycleRegistrar::class);
        $registry->register(model: PostMeta::class, policy: PostMetaRetentionPolicy::class);
        $registry->register(model: PostPromotion::class, policy: PostPromotionRetentionPolicy::class);
        $registry->register(model: Poll::class, policy: PollRetentionPolicy::class);
        $registry->register(model: PollVote::class, policy: PollVoteRetentionPolicy::class);
        $registry->registerErasure(
            contour: 'soc_host',
            handler: SocialErasureHandler::class,
            models: [PostMeta::class, PostPromotion::class, Poll::class, PollVote::class],
        );
    }
}
