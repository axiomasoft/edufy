<?php

declare(strict_types=1);

namespace Social\Infrastructure\SocKit;

use SocKit\Modules\Contracts\Module;
use SocKit\Modules\ModuleManifest;
use SocKit\Modules\ModuleRegistrar;
use SocKit\Posts\Internal\PostsModule;

final class EdufyPostsModule implements Module
{
    public function manifest(): ModuleManifest
    {
        return (new PostsModule)->manifest();
    }

    public function register(ModuleRegistrar $registrar): void
    {
        (new PostsModule)->register($registrar);
        $registrar->outboxConsumer('edufy.messenger', SocKitToMessengerOutboxConsumer::class);
    }
}
