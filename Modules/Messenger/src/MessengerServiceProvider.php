<?php

declare(strict_types=1);

namespace Messenger;

use Illuminate\Contracts\Routing\Registrar;
use Illuminate\Support\ServiceProvider;
use App\Runtime\RuntimeSelection;
use Messenger\Infrastructure\Composition\OwnerAdmission;
use Messenger\Domain\Models\BridgeEvent;
use Messenger\Domain\Models\ChannelMeta;
use Messenger\Domain\Models\HeldMessage;
use Messenger\Domain\Models\ModerationRecord;
use Messenger\Infrastructure\Erasure\MessengerErasureHandler;
use Messenger\Infrastructure\Lifecycle\BridgeEventRetentionPolicy;
use Messenger\Infrastructure\Lifecycle\ChannelMetaRetentionPolicy;
use Messenger\Infrastructure\Lifecycle\HeldMessageRetentionPolicy;
use Messenger\Infrastructure\Lifecycle\MessengerRetentionHoldReader;
use Messenger\Infrastructure\Lifecycle\ModerationRecordRetentionPolicy;
use Messenger\Infrastructure\MessengerServiceBindings;
use Messenger\Presentation\Http\Middleware\BlockPackageRoutes;
use Edufy\Kernel\Lifecycle\LifecycleRegistrar;
use Edufy\Kernel\Lifecycle\RetentionReaderRegistrar;

// Contracts is the only public module surface. Neighbor modules depend on Contracts,
// not this module's Application. Operations are verb+object without an Action suffix; Services stay internal.
final class MessengerServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $modulePath = dirname(__DIR__);
        $this->mergeConfigFrom(path: $modulePath.'/config/messenger.php', key: 'messenger');
        $this->mergeConfigFrom(path: $modulePath.'/config/chatom.php', key: 'chatom');

        MessengerServiceBindings::register(app: $this->app);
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

        $this->app->make(abstract: Registrar::class)
            ->aliasMiddleware(name: 'messenger.block_chatom_routes', class: BlockPackageRoutes::class);

        $registry = $this->app->make(LifecycleRegistrar::class);
        $this->app->make(RetentionReaderRegistrar::class)->register(id: 'community.messenger.retention_hold', readerClass: MessengerRetentionHoldReader::class, factory: fn () => $this->app->make(MessengerRetentionHoldReader::class));
        $registry->register(model: ChannelMeta::class, policy: ChannelMetaRetentionPolicy::class);
        $registry->register(model: HeldMessage::class, policy: HeldMessageRetentionPolicy::class);
        $registry->register(model: ModerationRecord::class, policy: ModerationRecordRetentionPolicy::class);
        $registry->register(model: BridgeEvent::class, policy: BridgeEventRetentionPolicy::class);
        $registry->registerErasure(
            contour: 'msg_host',
            handler: MessengerErasureHandler::class,
            models: [ChannelMeta::class, HeldMessage::class, ModerationRecord::class, BridgeEvent::class],
        );
    }
}
